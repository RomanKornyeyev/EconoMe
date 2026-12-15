<?php

namespace App\Controller;

use App\Budget\BudgetEvaluator;
use App\Entity\Transaction;
use App\Form\TransactionType;
use App\Pagination\PageSize;
use App\Repository\BudgetRepository;
use App\Repository\CategoryRepository;
use App\Repository\TransactionRepository;
use App\Repository\RecurringTransactionRepository;
use App\Service\AccountService;
use App\Service\TransactionDraftFactory;
use Knp\Component\Pager\PaginatorInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
class DashboardController extends AbstractController
{
    /** Aquí la lista convive con los gráficos: se empieza corto. */
    private const PER_PAGE_DEFAULT = 10;

    #[Route('/dashboard', name: 'dashboard')]
    public function index(
        Request $request,
        AccountService $accountService,
        TransactionRepository $transactionRepo,
        RecurringTransactionRepository $recurringRepo,
        PaginatorInterface $paginator,
        TransactionDraftFactory $draftFactory,
        CategoryRepository $categoryRepo,
        BudgetRepository $budgetRepo,
        BudgetEvaluator $budgetEvaluator,
    ): Response {
        $user = $this->getUser();

        $accounts = $accountService->getActiveAccountsForUser($user);

        if (empty($accounts)) {
            return $this->render('dashboard/index.html.twig', [
                'hasAccounts' => false,
            ]);
        }

        $account = $accountService->resolveCurrentAccount($request, $accounts);
        if (!$account) {
            throw $this->createNotFoundException('Cuenta no encontrada');
        }
        $this->denyAccessUnlessGranted('ACCOUNT_VIEW', $account);

        $year  = $request->query->getInt('year', (int)date('Y'));
        $month = $request->query->getInt('month', (int)date('m'));

        [$from, $to, $periodLabel] = $this->resolvePeriod($year, $month);

        $availableYears = $transactionRepo->findYearsWithTransactions($account);
        if (!in_array($year, $availableYears)) {
            $availableYears[] = $year;
            rsort($availableYears);
        }

        $availableMonths = $transactionRepo->findMonthsWithTransactions($account, $year);

        $categoryType = $request->query->getString('categoryType', Transaction::TYPE_EXPENSE);
        if (!in_array($categoryType, [Transaction::TYPE_EXPENSE, Transaction::TYPE_INCOME])) {
            $categoryType = Transaction::TYPE_EXPENSE;
        }

        $balance            = $transactionRepo->calculateBalance($account);
        $monthlyData        = $transactionRepo->findByAccountAndDateRange($account, $from, $to);
        $expensesByCategory = $transactionRepo->sumByCategory($account, $from, $to, $categoryType);
        $yearlyTotals        = $transactionRepo->monthlyTotals($account, $year);
        $activeRecurrings    = $recurringRepo->countActiveByAccount($account);
        // Panel de presupuestos y su KPI: cómo va cada uno en el periodo mirado.
        $budgetPanel         = $budgetEvaluator->panel(
            $account,
            $budgetRepo->findByAccount($account),
            $year,
            $month,
            new \DateTimeImmutable('today'),
        );

        $periodIncome  = '0';
        $periodExpense = '0';
        foreach ($monthlyData as $tx) {
            if ($tx->isIncome()) {
                $periodIncome  = bcadd($periodIncome, $tx->getAmount(), 2);
            } else {
                $periodExpense = bcadd($periodExpense, $tx->getAmount(), 2);
            }
        }

        // Derivados del resumen del período. Se calculan aquí y no en la
        // plantilla porque son datos, no presentación: la tarjeta de balance en
        // móvil pinta con ellos la barra ingresos/gastos y la línea de ahorro.
        $periodTotal   = bcadd($periodIncome, $periodExpense, 2);
        $periodSavings = bcsub($periodIncome, $periodExpense, 2);
        // null = «no hay nada que repartir / nada sobre lo que calcular un %».
        $incomeRatio  = bccomp($periodTotal, '0', 2) > 0
            ? (float) $periodIncome / (float) $periodTotal * 100
            : null;
        $savingsRatio = bccomp($periodIncome, '0', 2) > 0
            ? (float) $periodSavings / (float) $periodIncome * 100
            : null;

        [$chartMonthFrom, $chartMonthTo] = $this->resolveChartWindow($year, $month);

        $allowedSorts = ['date', 'name', 'amount', 'type', 'category'];
        $sortField = $request->query->getString('sortBy', 'date');
        $sortDir   = $request->query->getString('sortDir', 'desc');
        if (!in_array($sortField, $allowedSorts, true)) {
            $sortField = 'date';
        }

        $pagination = $paginator->paginate(
            $transactionRepo->findByFiltersQuery($account, $from, $to, null, null, false, null, $sortField, $sortDir),
            $request->query->getInt('page', 1),
            PageSize::fromRequest($request, self::PER_PAGE_DEFAULT)
        );

        $transaction = $draftFactory->create($account, $user);
        $transactionForm = $this->createForm(TransactionType::class, $transaction, [
            'currency' => $account->getCurrency(),
            'account'  => $account,
            'suggest'  => true, // el modal siempre crea: sugerir categoría
            'action'   => $this->generateUrl('transaction_create', ['account' => $account->getId()]),
        ]);

        return $this->render('dashboard/index.html.twig', [
            'redirectUrl'        => $request->getRequestUri(),
            'hasAccounts'        => true,
            'accounts'           => $accounts,
            'currentAccount'     => $account,
            'balance'            => $balance,
            'periodIncome'       => $periodIncome,
            'periodExpense'      => $periodExpense,
            'periodSavings'      => $periodSavings,
            'incomeRatio'        => $incomeRatio,
            'savingsRatio'       => $savingsRatio,
            'activeRecurrings'   => $activeRecurrings,
            'budgetPanel'        => $budgetPanel,
            'transactions'       => $pagination,
            // Para el desplegable de «Categorizar» de la barra de acciones en bloque
            'categories'         => $categoryRepo->findAllByAccount($account),
            'perPageOptions'     => PageSize::OPTIONS,
            'sortField'          => $sortField,
            'sortDir'            => $sortDir,
            // La descarga del listado, con las fechas del periodo y el orden de la tabla.
            'exportUrl'          => $this->generateUrl('transaction_export', [
                'account'   => $account->getId(),
                'date_from' => $from->format('Y-m-d'),
                'date_to'   => $to->format('Y-m-d'),
                'sortBy'    => $sortField,
                'sortDir'   => $sortDir,
            ]),
            'expensesByCategory' => $expensesByCategory,
            'yearlyTotals'       => $yearlyTotals,
            'chartMonthFrom'     => $chartMonthFrom,
            'chartMonthTo'       => $chartMonthTo,
            'year'               => $year,
            'month'              => $month,
            'from'               => $from,
            'to'                 => $to,
            'periodLabel'        => $periodLabel,
            'availableYears'     => $availableYears,
            'availableMonths'    => $availableMonths,
            'categoryType'       => $categoryType,
            'transactionForm'    => $transactionForm,
        ]);
    }

    /**
     * Salto de un sector del donut al listado de movimientos.
     *
     * Hace escala en el servidor —en vez de enlazar directamente a
     * transaction_index— para poder dejar un flash que diga qué se ha filtrado
     * y ofrezca la vuelta al dashboard. Como el aviso viaja por sesión y no por
     * la URL, el listado conserva sus enlaces limpios y el flash no reaparece al
     * ordenar o paginar.
     */
    #[Route('/dashboard/categoria', name: 'dashboard_category_drilldown', methods: ['GET'])]
    public function categoryDrilldown(
        Request $request,
        AccountService $accountService,
        CategoryRepository $categoryRepo,
    ): Response {
        $accounts = $accountService->getActiveAccountsForUser($this->getUser());
        $account  = $accountService->resolveCurrentAccount($request, $accounts);
        if (!$account) {
            return $this->redirectToRoute('dashboard');
        }
        $this->denyAccessUnlessGranted('ACCOUNT_VIEW', $account);

        $year  = $request->query->getInt('year', (int)date('Y'));
        $month = $request->query->getInt('month', (int)date('m'));
        [$from, $to, $periodLabel] = $this->resolvePeriod($year, $month);

        $type = $request->query->getString('type', Transaction::TYPE_EXPENSE);
        if (!in_array($type, [Transaction::TYPE_EXPENSE, Transaction::TYPE_INCOME], true)) {
            $type = Transaction::TYPE_EXPENSE;
        }

        // Igual que en transaction_index: -1 es «sin categoría», y una categoría
        // que no sea de esta cuenta se descarta en lugar de filtrar por ella.
        $categoryRaw = $request->query->getString('category');
        $categoryParam = null;
        $categoryPart  = '';
        if ($categoryRaw === '-1') {
            $categoryParam = -1;
            $categoryPart  = ', sin categoría';
        } elseif ($categoryRaw !== '') {
            foreach ($categoryRepo->findAllByAccount($account) as $category) {
                if ($category->getId() === (int) $categoryRaw) {
                    $categoryParam = $category->getId();
                    $categoryPart  = ', con categoría '
                        . htmlspecialchars($category->getName(), ENT_QUOTES, 'UTF-8');
                    break;
                }
            }
        }

        $this->addFlash('info_html', sprintf(
            '<a href="%s" class="alert-link"><i class="fa-solid fa-arrow-left me-1"></i>Volver</a>'
            . ' &nbsp;&middot;&nbsp; Filtrados %s de %s%s.',
            htmlspecialchars($this->generateUrl('dashboard', [
                'account'      => $account->getId(),
                'year'         => $year,
                'month'        => $month,
                'categoryType' => $type,
            ]), ENT_QUOTES, 'UTF-8'),
            $type === Transaction::TYPE_INCOME ? 'ingresos' : 'gastos',
            htmlspecialchars($periodLabel, ENT_QUOTES, 'UTF-8'),
            $categoryPart,
        ));

        return $this->redirectToRoute('transaction_index', array_filter([
            'account'   => $account->getId(),
            'date_from' => $from->format('Y-m-d'),
            'date_to'   => $to->format('Y-m-d'),
            'type'      => $type,
            'category'  => $categoryParam,
        ], fn($v) => $v !== null));
    }

    /**
     * Ventana de 6 meses del gráfico de barras: la vista corta que se ofrece
     * frente al año entero, y la que sale por defecto en móvil.
     *
     * Son los 6 meses que terminan en el mes seleccionado. Como el gráfico
     * solo tiene datos del año elegido, la ventana no se sale de él: de enero
     * a junio siempre se muestra ese primer semestre. Con «año completo» no
     * hay mes seleccionado, así que se toma el mes en curso si el año es el
     * actual y diciembre en cualquier año pasado.
     *
     * @return array{0: int, 1: int} meses inicial y final, 1-based
     */
    private function resolveChartWindow(int $year, int $month): array
    {
        $reference = ($month >= 1 && $month <= 12)
            ? $month
            : ($year === (int) date('Y') ? (int) date('n') : 12);

        $to = max(6, $reference);

        return [$to - 5, $to];
    }

    /**
     * Rango y etiqueta del período elegido en la barra de filtros.
     *
     * month = 0 (o fuera de rango, si llega manipulado) significa año completo.
     *
     * @return array{0: \DateTime, 1: \DateTime, 2: string}
     */
    private function resolvePeriod(int $year, int $month): array
    {
        $monthNames = ['enero','febrero','marzo','abril','mayo','junio','julio','agosto','septiembre','octubre','noviembre','diciembre'];

        if ($month < 1 || $month > 12) {
            return [new \DateTime("$year-01-01"), new \DateTime("$year-12-31"), (string) $year];
        }

        $from = new \DateTime("$year-$month-01");
        $to   = (new \DateTime("$year-$month-01"))->modify('last day of this month');

        return [$from, $to, $monthNames[$month - 1] . ' ' . $year];
    }
}
