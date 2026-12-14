<?php

namespace App\Controller;

use App\Budget\BudgetCalendar;
use App\Budget\BudgetEdit;
use App\Budget\BudgetEditor;
use App\Budget\BudgetEvaluator;
use App\Budget\BudgetFilter;
use App\Budget\BudgetPeriod;
use App\Entity\Account;
use App\Entity\Budget;
use App\Enum\Frequency;
use App\Form\BudgetEditType;
use App\Form\BudgetType;
use App\Pagination\PageSize;
use App\Repository\BudgetRepository;
use App\Repository\TransactionRepository;
use App\Service\AccountService;
use Doctrine\ORM\EntityManagerInterface;
use Knp\Component\Pager\PaginatorInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Página «Presupuestos»: tabla por periodo, detalle, alta, edición (fechas e
 * importe) y eliminar. Diseño en claude/presupuestos.md §5.2.
 *
 * Detalle, alta y edición viven solo en un modal (budget_modal_controller.js),
 * como en categorías: con XHR responden JSON {ok, body} y sin XHR vuelven a la
 * lista (con un flash si hacía falta; ver modalResponse()).
 *
 * Eliminar es un borrado lógico (Budget::softDelete()): uno eliminado da 404 en
 * todas las rutas, como si no existiera (visible()).
 */
#[IsGranted('ROLE_USER')]
#[Route('/budget', name: 'budget_')]
class BudgetController extends AbstractController
{
    /** Pocos presupuestos por cuenta: con 25 casi nunca hace falta paginar. */
    private const PER_PAGE_DEFAULT = 25;

    /**
     * Movimientos que lista el detalle, los más recientes. Un «toda la cuenta»
     * de un año entero puede tener miles: el resto, con «Abrir en Movimientos».
     */
    private const DETAIL_MOVEMENTS = 50;

    public function __construct(
        private AccountService $accountService,
        private BudgetRepository $budgetRepo,
        private BudgetEditor $editor,
        private BudgetEvaluator $evaluator,
        private EntityManagerInterface $em,
        private TransactionRepository $transactionRepo,
    ) {}

    // ── Tabla ────────────────────────────────────────────────────────────────

    /**
     * La tabla se comporta como el panel del dashboard (BudgetEvaluator::panel()):
     * en el periodo elegido (por defecto, el año en curso entero) cada presupuesto
     * sale con su barra o su tira, agrupados en gastos e ingresos. Encima, los
     * filtros (BudgetFilter); el periodo no es uno de ellos.
     */
    #[Route('', name: 'index', methods: ['GET'])]
    public function index(Request $request, PaginatorInterface $paginator): Response
    {
        $accounts = $this->accountService->getActiveAccountsForUser($this->getUser());
        if (empty($accounts)) {
            return $this->render('budget/index.html.twig', ['hasAccounts' => false]);
        }

        $account = $this->accountService->resolveCurrentAccount($request, $accounts);
        if (!$account) {
            throw $this->createNotFoundException('Cuenta no encontrada');
        }
        $this->denyAccessUnlessGranted('ACCOUNT_VIEW', $account);

        $today = new \DateTimeImmutable('today');
        [$year, $month] = $this->viewPeriod($request, $today);

        $all = $this->budgetRepo->findByAccount($account);
        $filters = BudgetFilter::fromQuery($request->query, $all);
        $budgets = $filters->apply($all, $today);
        $panel = $this->evaluator->panel($account, $budgets, $year, $month, $today);

        $page = max(1, $request->query->getInt('page', 1));
        $perPage = PageSize::fromRequest($request, self::PER_PAGE_DEFAULT);
        $rows = $paginator->paginate($panel->byType(), $page, $perPage);

        // Una página que se ha quedado vacía (se eliminó lo último que tenía): a la última que queda.
        if ($page > 1 && \count($rows) === 0) {
            return $this->redirectToRoute('budget_index', ['page' => max(1, (int) ceil($rows->getTotalItemCount() / $perPage))] + $request->query->all());
        }

        $years = BudgetCalendar::years($all, $today);
        if (!\in_array($year, $years, true)) {
            $years[] = $year;
            rsort($years);
        }

        return $this->render('budget/index.html.twig', [
            'hasAccounts'     => true,
            'accounts'        => $accounts,
            'currentAccount'  => $account,
            'hasBudgets'      => $all !== [],
            'panel'           => $panel,
            'rows'            => $rows,
            'perPageOptions'  => PageSize::OPTIONS,
            'filters'         => $filters,
            'categories'      => BudgetFilter::categoriesOf($all),
            'frequencies'     => BudgetFilter::frequenciesOf($all),
            'hasAccountWide'  => array_filter($all, fn (Budget $budget) => $budget->isAccountWide()) !== [],
            'year'            => $year,
            'month'           => $month,
            'availableYears'  => $years,
            'availableMonths' => BudgetCalendar::months($budgets, $year),
            'today'           => $today,
        ]);
    }

    // ── Detalle ──────────────────────────────────────────────────────────────

    /**
     * Detalle de un presupuesto (modal), desde la tabla o desde el panel del
     * dashboard (?from=dashboard): cómo va ahora, cómo fue en el año del periodo
     * que se mira y, en pestañas, sus periodos, su historial de importes y sus
     * movimientos. Sin XHR no hay página que pintar: a la tabla, en ese periodo.
     */
    #[Route('/{id}', name: 'show', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function show(Budget $budget, Request $request): Response
    {
        $this->visible($budget);
        $account = $budget->getAccount();
        $this->denyAccessUnlessGranted('ACCOUNT_VIEW', $account);

        $today = new \DateTimeImmutable('today');
        [$year, $month] = $this->viewPeriod($request, $today);
        if (!$request->isXmlHttpRequest()) {
            return $this->redirectToRoute('budget_index', ['account' => $account->getId(), 'year' => $year, 'month' => $month]);
        }

        // Siempre el año entero, aunque se mire un mes: ese mes ya se ve en la
        // fila que se ha pulsado y, si es el en curso, en «Ahora» (desde el
        // 14/12/2026; antes, el periodo de la vista). `month` sigue viajando
        // para volver al mismo sitio desde Movimientos.
        $panel = $this->evaluator->panel($account, [$budget], $year, 0, $today);
        $view = $panel->rows[0] ?? null;

        // Pestaña «Movimientos»: los de la vigencia dentro de la vista.
        $movements = null;
        if ($view !== null) {
            [$first, $last] = $view->validityInView();
            $movements = ['from' => $first->start, 'to' => $last->end]
                + $this->transactionRepo->forBudget($budget, $first->start, $last->end, self::DETAIL_MOVEMENTS);
        }

        return new JsonResponse([
            'ok'   => true,
            'body' => $this->renderView('budget/_detail.html.twig', [
                'budget'    => $budget,
                'now'       => $this->evaluator->current($account, [$budget], $today)[$budget->getId()],
                'view'      => $view,
                'viewLabel' => $panel->label,
                'year'      => $year,
                'month'     => $month,
                'current'   => $budget->periodAt($today),
                'changes'   => $budget->getSchedule()->changes(),
                'movements' => $movements,
                'canEdit'   => $this->isGranted('ACCOUNT_EDIT', $account),
                'today'     => $today,
                'fromDashboard' => $request->query->getString('from') === 'dashboard',
            ]),
        ]);
    }

    // ── Alta ─────────────────────────────────────────────────────────────────

    #[Route('/new', name: 'new', methods: ['GET', 'POST'])]
    public function new(Request $request): Response
    {
        $account = $this->em->getRepository(Account::class)->find($request->query->getInt('account'));
        if (!$account || $account->isDeleted()) {
            $this->addFlash('error', 'Cuenta no encontrada.');
            return $this->redirectToRoute('budget_index');
        }
        $this->denyAccessUnlessGranted('ACCOUNT_EDIT', $account);

        $today = new \DateTimeImmutable('today');
        $data = [
            'type'      => Budget::TYPE_EXPENSE,
            'scope'     => 'category',
            'frequency' => Frequency::Monthly,
            'start'     => BudgetPeriod::containing(Frequency::Monthly, $today)->key(),
            'end'       => null,
        ];

        // La frecuencia elegida decide qué periodos hay en inicio y fin (ver BudgetType).
        $frequency = $request->isMethod('POST')
            ? (Frequency::tryFrom((string) ($request->request->all('budget')['frequency'] ?? '')) ?? Frequency::Monthly)
            : $data['frequency'];

        $form = $this->createForm(BudgetType::class, $data, [
            'account'   => $account,
            'currency'  => $account->getCurrency(),
            'frequency' => $frequency,
            'today'     => $today,
            'action'    => $this->generateUrl('budget_new', ['account' => $account->getId()]),
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $values = $form->getData();
            /** @var Frequency $frequency */
            $frequency = $values['frequency'];
            $first = BudgetPeriod::containing($frequency, new \DateTimeImmutable($values['start']));
            $last = $values['end'] === null ? null : BudgetPeriod::containing($frequency, new \DateTimeImmutable($values['end']));
            $category = $values['scope'] === 'category' ? $values['category'] : null;

            $clash = $this->editor->findClash($account, $values['type'], $frequency, $category, $first, $last);
            if ($clash !== null) {
                $form->addError(new FormError($this->clashMessage($clash, $first)));
            } else {
                $budget = $this->editor->create($account, $this->getUser(), $values['type'], $frequency, $category, $first, $last, $values['amount']);
                $this->em->persist($budget);
                $this->em->flush();
                $this->addFlash('success', sprintf('Presupuesto «%s» creado.', $budget->getName()));

                return $this->saved($request, $account);
            }
        }

        return $this->modalResponse($request, $form, 'budget/_form_new.html.twig', [
            'currentAccount' => $account,
        ], $account);
    }

    // ── Editar: fechas e importe ────────────────────────────────────────────

    /**
     * Las fechas y el importe, en un solo envío: primero las fechas y luego el
     * importe, si se ha escrito (BudgetEditor::schedule()). Con fechas nuevas,
     * se comprueba que no se solape con otro igual.
     */
    #[Route('/{id}/edit', name: 'edit', methods: ['GET', 'POST'], requirements: ['id' => '\d+'])]
    public function edit(Budget $budget, Request $request): Response
    {
        $this->visible($budget);
        $this->denyAccessUnlessGranted('ACCOUNT_EDIT', $budget->getAccount());
        $today = new \DateTimeImmutable('today');

        $form = $this->editForm($budget, $today);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $edit = BudgetEdit::fromForm($budget, $form->getData());
            $clash = $this->editor->findEditClash($budget, $edit);
            if ($clash !== null) {
                $form->addError(new FormError($this->clashMessage($clash, $edit->first, true)));
            } else {
                $budget->applySchedule($this->editor->schedule($budget, $edit));
                $this->em->flush();
                $this->addFlash('success', sprintf('Presupuesto «%s» actualizado.', $budget->getName()));

                return $this->saved($request, $budget->getAccount());
            }
        }

        return $this->modalResponse($request, $form, 'budget/_form_edit.html.twig', $this->editView($budget, $today), $budget->getAccount());
    }

    /**
     * «Al guardar»: el efecto de la edición antes de guardarla. Recibe el
     * formulario de edición tal cual (budget-modal lo manda al escribir o al
     * cambiar algo) y devuelve el fragmento budget/_preview.html.twig. No guarda
     * nada.
     *
     * Si aún no hay nada que resumir (ni importe ni fechas nuevas), el
     * fragmento va vacío; con un importe que aún no vale («0», «12a»), 204: el
     * modal deja el resumen que tenía, sin que parpadee a cada tecla. Si las
     * fechas o el periodo no valen, o chocarían con otro presupuesto, da el
     * error.
     */
    #[Route('/{id}/preview', name: 'preview', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function preview(Budget $budget, Request $request): Response
    {
        $this->visible($budget);
        $this->denyAccessUnlessGranted('ACCOUNT_EDIT', $budget->getAccount());
        $today = new \DateTimeImmutable('today');

        // Solo lectura: sin CSRF, para no depender del token del envío. Pero el
        // navegador manda el formulario entero, _token incluido: sin
        // allow_extra_fields sería un campo de más y el formulario, inválido.
        $form = $this->editForm($budget, $today, ['csrf_protection' => false, 'allow_extra_fields' => true]);
        $form->handleRequest($request);

        $vars = ['preview' => null, 'error' => null, 'budget' => $budget, 'today' => $today];
        if (!$form->isSubmitted()) {
            return $this->render('budget/_preview.html.twig', $vars);
        }

        if (!$form->isValid()) {
            // Los del importe no se enseñan: es lo que se está tecleando.
            foreach ($form->getErrors(true) as $error) {
                if ($error->getOrigin()?->getName() !== 'amount') {
                    $vars['error'] = $error->getMessage();
                    break;
                }
            }
            if ($vars['error'] === null && (string) $form->get('amount')->getViewData() !== '') {
                return new Response(null, Response::HTTP_NO_CONTENT);
            }

            return $this->render('budget/_preview.html.twig', $vars);
        }

        $edit = BudgetEdit::fromForm($budget, $form->getData());
        $clash = $this->editor->findEditClash($budget, $edit);
        if ($clash !== null) {
            $vars['error'] = $this->clashMessage($clash, $edit->first, true);
        } else {
            $vars['preview'] = $this->editor->preview($budget, $edit, $today);
        }

        return $this->render('budget/_preview.html.twig', $vars);
    }

    /**
     * Quitar un cambio de importe del historial (del periodo en curso o
     * posterior). Con XHR devuelve el modal de edición entero, con el historial
     * abierto: es donde estaba el botón.
     */
    #[Route('/{id}/change/{key}/remove', name: 'change_remove', methods: ['POST'], requirements: ['id' => '\d+', 'key' => '\d{4}-\d{2}-\d{2}'])]
    public function removeChange(Budget $budget, string $key, Request $request): Response
    {
        $this->visible($budget);
        $this->denyAccessUnlessGranted('ACCOUNT_EDIT', $budget->getAccount());
        $today = new \DateTimeImmutable('today');

        if ($this->isCsrfTokenValid('budget_change' . $budget->getId(), $request->request->getString('_token'))) {
            $schedule = $budget->getSchedule();
            $change = $schedule->changeStartingAt($key);
            if ($change !== null && $change->isRemovable($budget->periodAt($today))) {
                $budget->applySchedule($schedule->without($change));
                $this->em->flush();
            }
        }

        if ($request->isXmlHttpRequest()) {
            $form = $this->editForm($budget, $today);

            return new JsonResponse([
                'ok'   => true,
                'body' => $this->renderView('budget/_form_edit.html.twig', $this->editView($budget, $today) + ['form' => $form->createView(), 'historyOpen' => true]),
            ]);
        }

        $this->addFlash('success', sprintf('Importe de «%s» actualizado.', $budget->getName()));

        return $this->redirectToRoute('budget_index', ['account' => $budget->getAccount()->getId()]);
    }

    // ── Eliminar ─────────────────────────────────────────────────────────────

    /** Borrado lógico: deja de verse en la página y en el dashboard, pero queda en la BD. */
    #[Route('/{id}/delete', name: 'delete', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function delete(Budget $budget, Request $request): Response
    {
        $this->visible($budget);
        $account = $budget->getAccount();
        $this->denyAccessUnlessGranted('ACCOUNT_EDIT', $account);

        if ($this->isCsrfTokenValid('budget_delete' . $budget->getId(), $request->request->getString('_token'))) {
            $name = $budget->getName();
            $budget->softDelete();
            $this->em->flush();
            $this->addFlash('success', sprintf('Presupuesto «%s» eliminado.', $name));
        }

        return $this->back($request, $account);
    }

    // ── Del detalle a los movimientos ───────────────────────────────────────

    /**
     * Salto de «Abrir en Movimientos» del detalle (hasta el 10/12/2026, también
     * de cada fila del panel del dashboard) a sus movimientos: el ámbito y el
     * tipo del presupuesto en las fechas que se miraban. Hace escala aquí, como
     * el drill-down del donut, para dejar un flash que diga qué se ha filtrado y ofrezca la vuelta: al dashboard o, con
     * ?back=budget, a la página de presupuestos, en el mismo periodo.
     */
    #[Route('/{id}/transactions', name: 'transactions', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function transactions(Budget $budget, Request $request): Response
    {
        $this->visible($budget);
        $account = $budget->getAccount();
        $this->denyAccessUnlessGranted('ACCOUNT_VIEW', $account);

        $period = $budget->periodAt(new \DateTimeImmutable('today'));
        $from = \DateTimeImmutable::createFromFormat('!Y-m-d', $request->query->getString('from')) ?: $period->start;
        $to = \DateTimeImmutable::createFromFormat('!Y-m-d', $request->query->getString('to')) ?: $period->end;

        $back = ['account' => $account->getId()];
        if ($request->query->has('year')) {
            $back += ['year' => $request->query->getInt('year'), 'month' => $request->query->getInt('month')];
        }
        $backRoute = $request->query->getString('back') === 'budget' ? 'budget_index' : 'dashboard';

        $this->addFlash('info_html', sprintf(
            '<a href="%s" class="alert-link"><i class="fa-solid fa-arrow-left me-1"></i>Volver</a>'
            . ' &nbsp;&middot;&nbsp; Filtrados %s %s, del %s al %s.',
            htmlspecialchars($this->generateUrl($backRoute, $back), ENT_QUOTES, 'UTF-8'),
            $budget->isExpense() ? 'gastos' : 'ingresos',
            $budget->isAccountWide()
                ? 'de toda la cuenta'
                : 'de ' . htmlspecialchars($budget->getName(), ENT_QUOTES, 'UTF-8'),
            $from->format('d/m/Y'),
            $to->format('d/m/Y'),
        ));

        return $this->redirectToRoute('transaction_index', array_filter([
            'account'   => $account->getId(),
            'date_from' => $from->format('Y-m-d'),
            'date_to'   => $to->format('Y-m-d'),
            'type'      => $budget->getType(),
            'category'  => $budget->getCategory()?->getId(),
        ], fn ($v) => $v !== null));
    }

    // ── Privado ──────────────────────────────────────────────────────────────

    /** Un presupuesto eliminado (borrado lógico) no existe para la app: 404, como uno que no existiera. */
    private function visible(Budget $budget): void
    {
        if ($budget->isDeleted()) {
            throw $this->createNotFoundException('Presupuesto no encontrado');
        }
    }

    /**
     * Periodo que se mira en la tabla y el detalle: ?year y ?month, como en el
     * dashboard, pero por defecto el año en curso entero (month 0).
     *
     * @return array{0: int, 1: int} año y mes (0 = año completo)
     */
    private function viewPeriod(Request $request, \DateTimeImmutable $today): array
    {
        $year = $request->query->getInt('year', (int) $today->format('Y'));
        $month = $request->query->getInt('month', 0);

        return [
            $year >= 1970 && $year <= 2999 ? $year : (int) $today->format('Y'),
            $month >= 1 && $month <= 12 ? $month : 0,
        ];
    }

    /**
     * Vuelta tras eliminar: a la página desde la que se envía, tal y como
     * estaba (periodo, filtros y página): la tabla, en una fila o en el modal,
     * o el dashboard, en el modal de su panel. Solo se fía de un Referer de una
     * de esas dos páginas; si no, a la tabla de la cuenta.
     */
    private function back(Request $request, Account $account): Response
    {
        $referer = parse_url((string) $request->headers->get('referer'));
        if (\is_array($referer)
            && ($referer['host'] ?? null) === $request->getHost()
            && \in_array($referer['path'] ?? null, [$this->generateUrl('budget_index'), $this->generateUrl('dashboard')], true)) {
            return $this->redirect($referer['path'] . (isset($referer['query']) ? '?' . $referer['query'] : ''));
        }

        return $this->redirectToRoute('budget_index', ['account' => $account->getId()]);
    }

    /** @param array<string, mixed> $options */
    private function editForm(Budget $budget, \DateTimeImmutable $today, array $options = []): FormInterface
    {
        return $this->createForm(BudgetEditType::class, BudgetEditType::initialData($budget, $today), $options + [
            'budget' => $budget,
            'today'  => $today,
            'action' => $this->generateUrl('budget_edit', ['id' => $budget->getId()]),
        ]);
    }

    /**
     * Variables del modal de edición (budget/_form_edit.html.twig), menos el form.
     * El importe de referencia es el del periodo en curso o, si aún no ha
     * empezado o ya terminó, el del primero o el último.
     *
     * @return array<string, mixed>
     */
    private function editView(Budget $budget, \DateTimeImmutable $today): array
    {
        $schedule = $budget->getSchedule();
        $reference = $budget->referencePeriod($today);

        return [
            'budget'    => $budget,
            'today'     => $today,
            'current'   => $budget->periodAt($today),
            'reference' => $reference,
            'amountNow' => $schedule->amountAt($reference),
            'changes'   => $schedule->changes(),
        ];
    }

    /** Guardado: el modal recarga la página (y ahí sale el flash); sin XHR, a la lista. */
    private function saved(Request $request, Account $account): Response
    {
        return $request->isXmlHttpRequest()
            ? new JsonResponse(['ok' => true])
            : $this->redirectToRoute('budget_index', ['account' => $account->getId()]);
    }

    /**
     * Formulario del modal, como CategoryController::handleForm():
     *   · XHR GET           → 200 {ok: true,  body}
     *   · XHR POST inválido → 422 {ok: false, body} con sus errores
     *   · sin XHR           → no hay página que pintar: a la lista con un flash.
     *
     * @param array<string, mixed> $vars
     */
    private function modalResponse(Request $request, FormInterface $form, string $template, array $vars, Account $account): Response
    {
        if ($request->isXmlHttpRequest()) {
            return new JsonResponse([
                'ok'   => !$form->isSubmitted(),
                'body' => $this->renderView($template, $vars + ['form' => $form->createView()]),
            ], $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK);
        }

        if ($form->isSubmitted()) {
            $errors = array_map(fn ($error) => $error->getMessage(), iterator_to_array($form->getErrors(true)));
            $this->addFlash('error', trim('No se pudo guardar. ' . implode(' ', array_unique($errors))));
        }

        return $this->redirectToRoute('budget_index', ['account' => $account->getId()]);
    }

    /** «límite mensual para Ocio», «meta semanal de toda la cuenta»: el otro de un solapamiento. */
    private function describe(Budget $budget): string
    {
        return mb_strtolower($budget->getKindLabel()) . ($budget->isAccountWide() ? ' de toda la cuenta' : ' para ' . $budget->getName());
    }

    /**
     * Por qué no se puede crear (o cambiar de fechas, con `editing`): con qué
     * presupuesto se solapa y cómo evitarlo. Si este empieza antes (rellenar el
     * pasado), terminando antes de que empiece el otro; si no, empezando cuando
     * el otro acabe.
     */
    private function clashMessage(Budget $clash, BudgetPeriod $first, bool $editing = false): string
    {
        $what = $this->describe($clash);
        $last = $clash->lastPeriod();

        if ($first->compare($clash->firstPeriod()) < 0) {
            return sprintf('Se solapa con tu %s, que empieza en %s. Termina en %s o antes.', $what, $clash->firstPeriod()->label(), $clash->firstPeriod()->previous()->label());
        }

        if ($last === null) {
            return $editing
                ? sprintf('Se solapa con tu %s, que sigue sin fecha de fin desde %s.', $what, $clash->firstPeriod()->label())
                : sprintf('Ya tienes %s %s. Cambia su importe con el lápiz, o ponle fecha de fin antes de crear otro.', $clash->isExpense() ? 'un' : 'una', $what);
        }

        return sprintf('Se solapa con tu %s, que sigue hasta %s. Empieza en %s o después.', $what, $last->label(), $last->next()->label());
    }
}
