<?php

namespace App\Controller;

use App\Budget\BudgetCalendar;
use App\Budget\BudgetEditor;
use App\Budget\BudgetEvaluator;
use App\Budget\BudgetFilter;
use App\Budget\BudgetPeriod;
use App\Entity\Account;
use App\Entity\Budget;
use App\Enum\Frequency;
use App\Form\BudgetAmountType;
use App\Form\BudgetType;
use App\Pagination\PageSize;
use App\Repository\BudgetRepository;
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
 * Página «Presupuestos»: tabla por periodo, detalle, alta, cambios de importe,
 * finalizar y eliminar. Diseño en claude/presupuestos.md §5.2.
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

    public function __construct(
        private AccountService $accountService,
        private BudgetRepository $budgetRepo,
        private BudgetEditor $editor,
        private BudgetEvaluator $evaluator,
        private EntityManagerInterface $em,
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
     * Detalle de un presupuesto (modal), desde la tabla: cómo va ahora, cómo fue
     * en el periodo que se mira, con su desglose, y su historial de importes.
     * Sin XHR no hay página que pintar: a la tabla, en ese periodo.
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

        $panel = $this->evaluator->panel($account, [$budget], $year, $month, $today);

        return new JsonResponse([
            'ok'   => true,
            'body' => $this->renderView('budget/_detail.html.twig', [
                'budget'    => $budget,
                'now'       => $this->evaluator->current($account, [$budget], $today)[$budget->getId()],
                'view'      => $panel->rows[0] ?? null,
                'viewLabel' => $panel->label,
                'year'      => $year,
                'month'     => $month,
                'current'   => $budget->periodAt($today),
                'changes'   => $budget->getSchedule()->changes(),
                'canEdit'   => $this->isGranted('ACCOUNT_EDIT', $account),
                'today'     => $today,
            ]),
        ]);
    }

    // ── Alta ─────────────────────────────────────────────────────────────────

    /**
     * Con ?from=<id> es «Crear uno igual»: el alta sale con los datos y el último
     * importe de ese presupuesto, empezando después de su fin si hace falta para
     * no solaparse.
     */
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
        $action = ['account' => $account->getId()];

        // «Crear uno igual»: empieza justo después del original, aunque eso sea
        // pasado (sin hueco), dentro de lo que se puede elegir.
        $source = $request->query->getInt('from') ? $this->budgetRepo->find($request->query->getInt('from')) : null;
        if ($source !== null && !$source->isDeleted() && $source->getAccount() === $account) {
            $last = $source->lastPeriod() ?? $source->periodAt($today);
            $frequency = $source->getFrequency();
            $options = BudgetType::periodOptions($today)['frequencies'][$frequency->value];
            $data = [
                'type'      => $source->getType(),
                'scope'     => $source->isAccountWide() ? 'account' : 'category',
                'category'  => $source->getCategory(),
                'frequency' => $frequency,
                'amount'    => $source->getSchedule()->amountAt($last),
                'start'     => min(max($last->next()->key(), $options['periods'][0][0]), $options['lastStart']),
                'end'       => null,
            ];
            $action['from'] = $source->getId();
        }

        // La frecuencia elegida decide qué periodos hay en inicio y fin (ver BudgetType).
        $frequency = $request->isMethod('POST')
            ? (Frequency::tryFrom((string) ($request->request->all('budget')['frequency'] ?? '')) ?? Frequency::Monthly)
            : $data['frequency'];

        $form = $this->createForm(BudgetType::class, $data, [
            'account'   => $account,
            'currency'  => $account->getCurrency(),
            'frequency' => $frequency,
            'today'     => $today,
            'action'    => $this->generateUrl('budget_new', $action),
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

    // ── Cambiar el importe ──────────────────────────────────────────────────

    #[Route('/{id}/edit', name: 'edit', methods: ['GET', 'POST'], requirements: ['id' => '\d+'])]
    public function edit(Budget $budget, Request $request): Response
    {
        $this->visible($budget);
        $this->denyAccessUnlessGranted('ACCOUNT_EDIT', $budget->getAccount());
        $today = new \DateTimeImmutable('today');

        $form = $this->amountForm($budget, $today);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            ['scope' => $scope, 'period' => $key, 'amount' => $amount] = $form->getData();
            $period = $scope === BudgetAmountType::SCOPE_ALL
                ? $budget->firstPeriod()
                : BudgetPeriod::containing($budget->getFrequency(), new \DateTimeImmutable($key));
            $budget->applySchedule($this->editor->scheduleWith($budget, $scope, $period, $amount));
            $this->em->flush();
            $this->addFlash('success', sprintf('Importe de «%s» actualizado.', $budget->getName()));

            return $this->saved($request, $budget->getAccount());
        }

        return $this->modalResponse($request, $form, 'budget/_form_edit.html.twig', $this->editView($budget, $today), $budget->getAccount());
    }

    /**
     * «Qué va a pasar»: el efecto del cambio de importe antes de guardarlo. Recibe
     * el formulario de edición tal cual (budget-modal lo manda al escribir) y
     * devuelve el fragmento budget/_preview.html.twig. No guarda nada.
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
        $form = $this->amountForm($budget, $today, ['csrf_protection' => false, 'allow_extra_fields' => true]);
        $form->handleRequest($request);

        if (!$form->isSubmitted() || !$form->isValid()) {
            return $this->render('budget/_preview.html.twig', ['preview' => null, 'budget' => $budget]);
        }

        ['scope' => $scope, 'period' => $key, 'amount' => $amount] = $form->getData();
        $period = $scope === BudgetAmountType::SCOPE_ALL
            ? $budget->firstPeriod()
            : BudgetPeriod::containing($budget->getFrequency(), new \DateTimeImmutable($key));

        return $this->render('budget/_preview.html.twig', [
            'preview' => $this->editor->preview($budget, $scope, $period, $amount, $today),
            'budget'  => $budget,
        ]);
    }

    /** Quitar un cambio de importe del historial (del periodo en curso o posterior). */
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
            $form = $this->amountForm($budget, $today);

            return new JsonResponse([
                'ok'   => true,
                'body' => $this->renderView('budget/_form_edit.html.twig', $this->editView($budget, $today) + ['form' => $form->createView()]),
            ]);
        }

        $this->addFlash('success', sprintf('Importe de «%s» actualizado.', $budget->getName()));

        return $this->redirectToRoute('budget_index', ['account' => $budget->getAccount()->getId()]);
    }

    /**
     * Quitar el fin de uno que aún no ha terminado (deshacer finalizar), desde
     * el modal de edición. Si chocaría con otro igual que empieza después, no se
     * quita y el modal lo explica.
     */
    #[Route('/{id}/remove-end', name: 'remove_end', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function removeEnd(Budget $budget, Request $request): Response
    {
        $this->visible($budget);
        $this->denyAccessUnlessGranted('ACCOUNT_EDIT', $budget->getAccount());
        $today = new \DateTimeImmutable('today');

        $error = null;
        if ($this->isCsrfTokenValid('budget_remove_end' . $budget->getId(), $request->request->getString('_token'))
            && $budget->lastPeriod() !== null && !$budget->hasEnded($today)) {
            $clash = $this->editor->removeEnd($budget);
            if ($clash === null) {
                $this->em->flush();
                $this->addFlash('success', sprintf('Presupuesto «%s»: ya no tiene fin.', $budget->getName()));
            } else {
                $error = sprintf('No se puede quitar el fin: se solaparía con tu %s, que empieza en %s.', $this->describe($clash), $clash->firstPeriod()->label());
            }
        }

        if ($request->isXmlHttpRequest()) {
            $form = $this->amountForm($budget, $today);

            return new JsonResponse([
                'ok'   => true,
                'body' => $this->renderView('budget/_form_edit.html.twig', $this->editView($budget, $today) + [
                    'form'           => $form->createView(),
                    'removeEndError' => $error,
                ]),
            ]);
        }

        if ($error !== null) {
            $this->addFlash('error', $error);
        }

        return $this->back($request, $budget->getAccount());
    }

    // ── Finalizar y eliminar ────────────────────────────────────────────────

    #[Route('/{id}/finalize', name: 'finalize', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function finalize(Budget $budget, Request $request): Response
    {
        $this->visible($budget);
        $account = $budget->getAccount();
        $this->denyAccessUnlessGranted('ACCOUNT_EDIT', $account);

        if ($this->isCsrfTokenValid('budget_finalize' . $budget->getId(), $request->request->getString('_token'))) {
            $today = new \DateTimeImmutable('today');
            $name = $budget->getName();
            if ($this->editor->finalize($budget, $today)) {
                $this->addFlash('success', sprintf('Presupuesto «%s» finalizado: deja de contar después de %s. Su historial se conserva.', $name, $budget->periodAt($today)->labelWithArticle()));
            } else {
                $budget->softDelete();
                $this->addFlash('success', sprintf('Presupuesto «%s» eliminado: aún no había empezado.', $name));
            }
            $this->em->flush();
        }

        return $this->back($request, $account);
    }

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

    // ── Del panel del dashboard a los movimientos ───────────────────────────

    /**
     * Salto de una fila del panel (o del detalle de la página) a sus
     * movimientos: el ámbito y el tipo del presupuesto en las fechas que se
     * miraban. Hace escala aquí, como el drill-down del donut, para dejar un
     * flash que diga qué se ha filtrado y ofrezca la vuelta: al dashboard o, con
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
     * Vuelta tras finalizar o eliminar: a la tabla tal y como estaba (periodo,
     * filtros y página), que es la página desde la que se envían, tanto en una
     * fila como en el modal. Solo se fía de un Referer de esa misma página; si
     * no, a la tabla de la cuenta.
     */
    private function back(Request $request, Account $account): Response
    {
        $referer = parse_url((string) $request->headers->get('referer'));
        if (\is_array($referer)
            && ($referer['host'] ?? null) === $request->getHost()
            && ($referer['path'] ?? null) === $this->generateUrl('budget_index')) {
            return $this->redirect($referer['path'] . (isset($referer['query']) ? '?' . $referer['query'] : ''));
        }

        return $this->redirectToRoute('budget_index', ['account' => $account->getId()]);
    }

    /** @param array<string, mixed> $options */
    private function amountForm(Budget $budget, \DateTimeImmutable $today, array $options = []): FormInterface
    {
        return $this->createForm(BudgetAmountType::class, [
            'scope'  => BudgetAmountType::SCOPE_FROM,
            'period' => BudgetAmountType::firstEditable($budget, $today)->key(),
        ], $options + [
            'budget' => $budget,
            'today'  => $today,
            'action' => $this->generateUrl('budget_edit', ['id' => $budget->getId()]),
        ]);
    }

    /**
     * Variables del modal de edición (budget/_form_edit.html.twig), menos el form.
     *
     * @return array<string, mixed>
     */
    private function editView(Budget $budget, \DateTimeImmutable $today): array
    {
        $schedule = $budget->getSchedule();
        $current = $budget->periodAt($today);

        return [
            'budget'   => $budget,
            'current'  => $current,
            'editable' => BudgetAmountType::firstEditable($budget, $today),
            'amountNow' => $schedule->amountAt(BudgetAmountType::firstEditable($budget, $today)),
            'changes'  => $schedule->changes(),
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
     * Por qué no se puede crear: con qué presupuesto se solapa y cómo evitarlo.
     * Si el nuevo empieza antes (rellenar el pasado), terminando antes de que
     * empiece el otro; si no, empezando cuando el otro acabe.
     */
    private function clashMessage(Budget $clash, BudgetPeriod $first): string
    {
        $what = $this->describe($clash);
        $last = $clash->lastPeriod();

        if ($first->compare($clash->firstPeriod()) < 0) {
            return sprintf('Se solapa con tu %s, que empieza en %s. Termina en %s o antes.', $what, $clash->firstPeriod()->label(), $clash->firstPeriod()->previous()->label());
        }

        return $last === null
            ? sprintf('Ya tienes %s %s. Cambia su importe con el lápiz, o finalízalo antes de crear otro.', $clash->isExpense() ? 'un' : 'una', $what)
            : sprintf('Se solapa con tu %s, que sigue hasta %s. Empieza en %s o después.', $what, $last->label(), $last->next()->label());
    }
}
