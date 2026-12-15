<?php

namespace App\Controller;

use App\Entity\Account;
use App\Entity\Category;
use App\Entity\Transaction;
use App\Form\TransactionType;
use App\Pagination\PageSize;
use App\Repository\CategoryRepository;
use App\Repository\TransactionRepository;
use App\Service\AccountService;
use App\Service\CategorySuggester;
use App\Service\CategoryUsage;
use App\Service\TransactionDraftFactory;
use App\Service\TransactionExporter;
use Doctrine\ORM\EntityManagerInterface;
use Knp\Component\Pager\PaginatorInterface;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\String\Slugger\AsciiSlugger;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * @phpstan-type Filters array{dateFrom: ?\DateTime, dateTo: ?\DateTime, type: ?string,
 *                             categoryId: ?int, noCategory: bool, search: ?string,
 *                             amountFrom: ?float, amountTo: ?float}
 */
#[IsGranted('ROLE_USER')]
#[Route('/transaction', name: 'transaction_')]
class TransactionController extends AbstractController
{
    /** Listado completo: se asume que se viene a revisar movimientos en bloque. */
    private const PER_PAGE_DEFAULT = 25;

    /** Parámetros de la query que son filtros (los lee {@see readFilters()}). */
    private const FILTER_PARAMS = ['date_from', 'date_to', 'type', 'category', 'search', 'amount_from', 'amount_to'];

    /** Nº de altas de la tanda en curso del modal. Ver {@see flashModalSave()}. */
    private const FLASH_BATCH_KEY = 'tx.flash_batch';

    public function __construct(
        private AccountService $accountService,
        private TransactionRepository $transactionRepo,
        private CategoryRepository $categoryRepo,
        private EntityManagerInterface $em,
        private TransactionDraftFactory $draftFactory,
        private CategoryUsage $categoryUsage,
    ) {}

    #[Route('', name: 'index')]
    public function index(Request $request, PaginatorInterface $paginator): Response
    {
        $user = $this->getUser();
        $accounts = $this->accountService->getActiveAccountsForUser($user);

        if (empty($accounts)) {
            return $this->render('transaction/no_account.html.twig');
        }

        $account = $this->accountService->resolveCurrentAccount($request, $accounts);
        $this->denyAccessUnlessGranted('ACCOUNT_VIEW', $account);

        $categories = $this->categoryRepo->findAllByAccount($account);
        $filters = $this->listFilters($request, $categories);
        [$sortField, $sortDir] = self::readSort($request);

        $perPage = PageSize::fromRequest($request, self::PER_PAGE_DEFAULT);

        $query = $this->filtersQuery($account, $filters, $sortField, $sortDir);

        $pagination = $paginator->paginate(
            $query,
            $request->query->getInt('page', 1),
            $perPage
        );

        // Modal de alta rápida: es esta la página donde uno se sienta a meter un
        // extracto entero, así que no tiene sentido mandarle al formulario de
        // página completa. Solo se construye si puede escribir en la cuenta.
        $transactionForm = null;
        if ($this->isGranted('ACCOUNT_EDIT', $account)) {
            $transactionForm = $this->createForm(
                TransactionType::class,
                $this->draftFactory->create($account, $user),
                [
                    'currency' => $account->getCurrency(),
                    'account'  => $account,
                    'suggest'  => true, // el modal siempre crea: sugerir categoría
                    'action'   => $this->generateUrl('transaction_create', ['account' => $account->getId()]),
                ]
            );
        }

        return $this->render('transaction/index.html.twig', [
            'accounts'        => $accounts,
            'currentAccount'  => $account,
            'pagination'      => $pagination,
            'categories'      => $categories,
            // Tipos de movimiento usados por cada categoría: los filtros ocultan
            // las que no tienen ninguno del tipo elegido.
            'categoryTypes'   => $this->categoryUsage->typesByCategory($account),
            'transactionForm' => $transactionForm,
            'redirectUrl'     => $request->getRequestUri(),
            'dateFrom'        => $filters['dateFrom'],
            'dateTo'          => $filters['dateTo'],
            'currentType'     => $filters['type'],
            'currentCategory' => $filters['noCategory'] ? -1 : $filters['categoryId'],
            'currentSearch'      => $filters['search'],
            'currentAmountFrom'  => $filters['amountFrom'],
            'currentAmountTo'    => $filters['amountTo'],
            'sortField'          => $sortField,
            'sortDir'            => $sortDir,
            'perPage'            => $perPage,
            'perPageOptions'     => PageSize::OPTIONS,
            // La misma query (filtros y orden), sin la paginación.
            'exportUrl'          => $this->generateUrl('transaction_export',
                ['account' => $account->getId()] + array_diff_key($request->query->all(), ['page' => true, 'perPage' => true])),
        ]);
    }

    /**
     * Descarga en Excel de los movimientos que da el listado con los filtros y
     * el orden de la query, todos, sin paginar. La usan el listado y la tabla
     * del dashboard, que la enlaza con las fechas de su periodo. Basta con
     * poder ver la cuenta.
     */
    #[Route('/export', name: 'export', methods: ['GET'])]
    public function export(Request $request, TransactionExporter $exporter): Response
    {
        $accounts = $this->accountService->getActiveAccountsForUser($this->getUser());
        if (empty($accounts)) {
            return $this->redirectToRoute('transaction_index');
        }

        $account = $this->accountService->resolveCurrentAccount($request, $accounts);
        $this->denyAccessUnlessGranted('ACCOUNT_VIEW', $account);

        $filters = $this->listFilters($request, $this->categoryRepo->findAllByAccount($account));
        [$sortField, $sortDir] = self::readSort($request);
        // La categoría en la misma consulta (no una por fila), recorriendo los
        // resultados sin cargarlos todos a la vez.
        $transactions = $this->filtersQuery($account, $filters, $sortField, $sortDir)
            ->addSelect('cat')
            ->getQuery()
            ->toIterable();
        $spreadsheet = $exporter->spreadsheet($transactions, $account->getCurrency());

        // «movimientos-cuenta-conjunta-2026-12-01-a-2026-12-31.xlsx»
        $name = 'movimientos-' . strtolower((new AsciiSlugger('es'))->slug($account->getName()));
        if ($filters['dateFrom'] !== null || $filters['dateTo'] !== null) {
            $name .= '-' . ($filters['dateFrom']?->format('Y-m-d') ?? 'inicio') . '-a-' . ($filters['dateTo']?->format('Y-m-d') ?? 'hoy');
        }

        $response = new StreamedResponse(fn () => (new Xlsx($spreadsheet))->save('php://output'));
        $response->headers->set('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $response->headers->set('Content-Disposition', HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $name . '.xlsx'));
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }

    /**
     * Nº de movimientos que daría el listado con los filtros de la query.
     *
     * Lo consulta el panel de filtros del móvil (tx_filters_controller.js) para
     * anunciar en su botón cuántos resultados hay antes de aplicarlos. Lee los
     * filtros con el mismo {@see readFilters()} que el listado: si cada uno
     * llevara su versión, el botón prometería una cifra y el listado daría otra.
     */
    #[Route('/count', name: 'count', methods: ['GET'])]
    public function count(Request $request, PaginatorInterface $paginator): JsonResponse
    {
        $accounts = $this->accountService->getActiveAccountsForUser($this->getUser());
        if (empty($accounts)) {
            return new JsonResponse(['count' => 0]);
        }

        $account = $this->accountService->resolveCurrentAccount($request, $accounts);
        $this->denyAccessUnlessGranted('ACCOUNT_VIEW', $account);

        $filters = $this->readFilters($request, $this->categoryRepo->findAllByAccount($account));

        // Página de un elemento: solo interesa el total, que KnpPaginator saca
        // con su propia consulta COUNT.
        $count = $paginator->paginate($this->filtersQuery($account, $filters), 1, 1)->getTotalItemCount();

        return new JsonResponse(['count' => $count]);
    }

    /**
     * Filtros del listado y de su descarga: los de la query y, si no viene
     * ninguno, el mes en curso.
     *
     * Entrar sin ningún filtro en la URL (menú, pestañas, tras guardar) abre el
     * mes en curso. Basta con que venga uno, aunque sea vacío, para respetarlo:
     * así «Limpiar» (que manda date_from vacío) enseña todo, y el drill-down de
     * una categoría no se queda recortado a este mes. /count no lo usa: recibe
     * siempre las fechas explícitas.
     *
     * @param Category[] $categories
     *
     * @return Filters
     */
    private function listFilters(Request $request, array $categories): array
    {
        $filters = $this->readFilters($request, $categories);
        if (!array_intersect(self::FILTER_PARAMS, array_keys($request->query->all()))) {
            $filters['dateFrom'] = new \DateTime('first day of this month 00:00:00');
            $filters['dateTo']   = new \DateTime('last day of this month 23:59:59');
        }

        return $filters;
    }

    /**
     * Orden de la query (sortBy, sortDir), con la fecha si no es uno conocido.
     *
     * @return array{0: string, 1: string}
     */
    private static function readSort(Request $request): array
    {
        $sortField = $request->query->getString('sortBy', 'date');
        if (!in_array($sortField, ['date', 'name', 'amount', 'type', 'category'], true)) {
            $sortField = 'date';
        }

        return [$sortField, $request->query->getString('sortDir', 'desc')];
    }

    /**
     * Filtros del listado leídos de la query, ya saneados.
     *
     * @param Category[] $categories categorías de la cuenta, para descartar un
     *                               filtro de categoría ajeno a ella
     *
     * @return Filters
     */
    private function readFilters(Request $request, array $categories): array
    {
        $dateFrom = null;
        $dateTo   = null;
        if ($raw = $request->query->get('date_from', '')) {
            $dateFrom = \DateTime::createFromFormat('Y-m-d', $raw) ?: null;
            if ($dateFrom) {
                $dateFrom->setTime(0, 0, 0);
            }
        }
        if ($raw = $request->query->get('date_to', '')) {
            $dateTo = \DateTime::createFromFormat('Y-m-d', $raw) ?: null;
            if ($dateTo) {
                $dateTo->setTime(23, 59, 59);
            }
        }
        $type = $request->query->get('type') ?: null;
        $categoryRaw = $request->query->get('category', '');
        $noCategory = ($categoryRaw === '-1');
        $categoryId = (!$noCategory && $categoryRaw !== '') ? (int) $categoryRaw : null;

        // Descarta un filtro de categoría que no pertenece a la cuenta actual
        // (arrastrado al cambiar de cuenta, o desde una URL antigua/compartida)
        if ($categoryId !== null && !in_array($categoryId, array_map(fn($c) => $c->getId(), $categories), true)) {
            $categoryId = null;
        }
        $search = trim($request->query->get('search', '')) ?: null;

        $amountFrom = null;
        $amountTo   = null;
        if ($request->query->get('amount_from', '') !== '') {
            $amountFrom = (float) $request->query->get('amount_from');
        }
        if ($request->query->get('amount_to', '') !== '') {
            $amountTo = (float) $request->query->get('amount_to');
        }

        return compact('dateFrom', 'dateTo', 'type', 'categoryId', 'noCategory', 'search', 'amountFrom', 'amountTo');
    }

    /** @param Filters $f */
    private function filtersQuery(Account $account, array $f, string $sortField = 'date', string $sortDir = 'desc'): \Doctrine\ORM\QueryBuilder
    {
        return $this->transactionRepo->findByFiltersQuery(
            $account, $f['dateFrom'], $f['dateTo'], $f['type'], $f['categoryId'], $f['noCategory'],
            $f['search'], $sortField, $sortDir, $f['amountFrom'], $f['amountTo']
        );
    }

    /**
     * Alta y edición de un movimiento.
     *
     * Sirve dos clientes a la vez, según la petición sea XHR o no:
     *
     *  · XHR — es el flujo normal desde v1.4.0. El modal pide aquí el formulario
     *    (GET) y envía aquí el guardado (POST), y siempre se responde JSON.
     *  · Navegación normal — renderiza `transaction/edit.html.twig`, la vista de
     *    página completa. **Ya nada de la aplicación enlaza a ella**: el listado y
     *    el dashboard abren el modal. Se mantiene viva y funcional a propósito,
     *    para no romper URLs guardadas ni el uso sin JavaScript, pero cualquier
     *    cambio de comportamiento hay que llevarlo también a la rama XHR, que es
     *    la que ve el usuario. Ver README.dev.md (v1.4.0).
     */
    #[Route('/create', name: 'create')]
    #[Route('/{id}/edit', name: 'edit', requirements: ['id' => '\d+'])]
    public function edit(Request $request, ?Transaction $transaction = null): Response
    {
        if ($transaction === null) {
            $accountId = $request->query->getInt('account');
            $account = $this->em->getRepository(Account::class)->find($accountId);

            if (!$account) {
                $this->addFlash('error', 'Cuenta no encontrada.');
                return $this->redirectToRoute('transaction_index');
            }

            $this->denyAccessUnlessGranted('ACCOUNT_EDIT', $account);
            $transaction = $this->draftFactory->create($account, $this->getUser());
            $isNew = true;
        } else {
            $this->denyAccessUnlessGranted('ACCOUNT_EDIT', $transaction->getAccount());
            $account = $transaction->getAccount();
            $isNew = false;
        }

        $form = $this->createForm(TransactionType::class, $transaction, [
            'currency' => $account->getCurrency(),
            'account'  => $account,
            'suggest'  => $isNew, // sugerir categoría solo al crear
        ]);
        $form->handleRequest($request);

        // El modal pide el formulario de edición ya renderizado: se le devuelve
        // solo el cuerpo, más lo que necesita para reetiquetarse (título, cuenta
        // y a dónde enviar). El <form> del modal, con su _token, no se toca.
        if (!$isNew && !$form->isSubmitted() && $request->isXmlHttpRequest()) {
            return new JsonResponse([
                'ok'      => true,
                'action'  => $this->generateUrl('transaction_edit', ['id' => $transaction->getId()]),
                'account' => $account->getName(),
                'body'    => $this->renderView('transaction/_form_transaction.html.twig', [
                    'form'    => $form->createView(),
                    'suggest' => false,
                ]),
            ]);
        }

        if ($form->isSubmitted() && $form->isValid()) {
            if ($isNew) {
                $this->em->persist($transaction);
            }
            $this->em->flush();

            if ($isNew) {
                // La siguiente alta en esta cuenta arrancará en esta fecha
                $this->draftFactory->remember($transaction);
            }

            // Desde el modal no hay redirección que dar: se queda abierto (alta
            // encadenada) o lo cierra el propio cliente (edición). Solo se devuelve
            // la confirmación que pintar en la franja.
            if ($request->isXmlHttpRequest()) {
                $this->flashModalSave($request, $isNew);

                return new JsonResponse([
                    'ok'   => true,
                    'item' => $this->renderView('transaction/_added_item.html.twig', [
                        'tx' => $transaction,
                    ]),
                ]);
            }

            $redirectUrl = $request->request->get('_redirect_url');
            $dashboardUrl = $this->generateUrl('dashboard', ['account' => $account->getId()]);
            // Sin CTA al dashboard si el movimiento se creó desde el propio dashboard
            $backToDashboard = $redirectUrl && str_starts_with($redirectUrl, $this->generateUrl('dashboard'));

            if ($isNew && !$backToDashboard) {
                $this->addFlash('success_html', sprintf(
                    'Movimiento registrado. <a href="%s" class="alert-link">Ver en el dashboard</a>.',
                    $dashboardUrl
                ));
            } else {
                $this->addFlash('success', $isNew ? 'Movimiento registrado.' : 'Movimiento actualizado.');
            }

            if ($redirectUrl && str_starts_with($redirectUrl, '/')) {
                return $this->redirect($redirectUrl);
            }

            return $this->redirectToRoute('transaction_index', ['account' => $account->getId()]);
        }

        // Envío con errores desde el modal: se devuelve solo el cuerpo del
        // formulario. Deliberadamente NO se toca el form_start/form_end del modal,
        // para que el _token que vive ahí sobreviva y el reintento siga siendo
        // válido (el id del token es el nombre del formulario, `transaction`, así
        // que el mismo sirve para alta y para edición).
        if ($form->isSubmitted() && $request->isXmlHttpRequest()) {
            return new JsonResponse([
                'ok'   => false,
                'body' => $this->renderView('transaction/_form_transaction.html.twig', [
                    'form'    => $form->createView(),
                    'suggest' => $isNew,
                ]),
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return $this->render('transaction/edit.html.twig', [
            'form'        => $form,
            'transaction' => $transaction,
            'account'     => $account,
            'isNew'       => $isNew,
        ]);
    }

    /**
     * Deja preparado el aviso que verá el usuario cuando el modal se cierre.
     *
     * El modal guarda por AJAX, así que no hay respuesta que pintar: el flash se
     * queda en la sesión y lo muestra la recarga que el propio modal dispara al
     * cerrarse. Sin esto, meter un movimiento suelto no daba ningún acuse de
     * recibo en la página — la franja del modal se va con él.
     *
     * Se usa `set()` y no `addFlash()` porque este último acumula: una tanda de
     * cinco altas dejaría cinco alertas apiladas. Reemplazando, siempre hay una.
     *
     * Y el propio flash sin consumir hace de marca de tanda: si al guardar sigue
     * ahí, es que la página no se ha recargado y seguimos en la misma tanda, así
     * que el contador suma; si no está, la tanda empieza de cero. Se limpia solo,
     * porque pintar la página consume el flash.
     */
    private function flashModalSave(Request $request, bool $isNew): void
    {
        // hasSession() antes de getSession(): este último lanza excepción si no la
        // hay, y el aviso nunca debe poder tumbar un guardado que ya salió bien.
        if (!$request->hasSession()) {
            return;
        }

        $session = $request->getSession();
        if (!$session instanceof FlashBagAwareSessionInterface) {
            return;
        }

        $bag = $session->getFlashBag();

        if (!$isNew) {
            // Editar cierra el modal de inmediato: no hay tanda que contar.
            $session->remove(self::FLASH_BATCH_KEY);
            $bag->set('success', 'Movimiento actualizado.');

            return;
        }

        $count = $bag->peek('success') !== []
            ? $session->get(self::FLASH_BATCH_KEY, 0) + 1
            : 1;
        $session->set(self::FLASH_BATCH_KEY, $count);

        $bag->set('success', $count === 1
            ? '1 movimiento añadido.'
            : sprintf('%d movimientos añadidos.', $count));
    }

    /**
     * Sugerencia de categoría para un movimiento nuevo, según el historial de
     * la cuenta. Devuelve el chip HTML a inyectar (patrón AJAX de user-search),
     * o 204 sin cuerpo cuando no hay nada que sugerir.
     */
    #[Route('/suggest-category', name: 'suggest_category', methods: ['GET'])]
    public function suggestCategory(Request $request, CategorySuggester $suggester): Response
    {
        $account = $this->em->getRepository(Account::class)->find($request->query->getInt('account'));
        if (!$account) {
            return new Response('', Response::HTTP_NO_CONTENT);
        }
        // Solo quien puede crear movimientos en la cuenta recibe sugerencias:
        // evita filtrar nombres/categorías de cuentas ajenas.
        $this->denyAccessUnlessGranted('ACCOUNT_EDIT', $account);

        $name = trim((string) $request->query->get('name', ''));
        $type = (string) $request->query->get('type', Transaction::TYPE_EXPENSE);

        $suggestion = $suggester->suggestFor($account, $name, $type);
        if ($suggestion === null) {
            return new Response('', Response::HTTP_NO_CONTENT);
        }

        return $this->render('transaction/_category_suggestion.html.twig', [
            'suggestion' => $suggestion,
        ]);
    }

    /**
     * Nombres ya usados en la cuenta que empiezan por lo escrito, para el
     * <datalist> del campo nombre (ver name_suggest_controller.js). Sustituye al
     * autocompletado del navegador, que no se puede limitar y repite cada
     * variante de mayúsculas por separado.
     */
    #[Route('/suggest-names', name: 'suggest_names', methods: ['GET'])]
    public function suggestNames(Request $request, TransactionRepository $transactionRepo): JsonResponse
    {
        $account = $this->em->getRepository(Account::class)->find($request->query->getInt('account'));
        if (!$account) {
            return new JsonResponse([]);
        }
        // Mismo criterio que la sugerencia de categoría: no filtrar nombres de
        // cuentas ajenas.
        $this->denyAccessUnlessGranted('ACCOUNT_EDIT', $account);

        $prefix = trim((string) $request->query->get('q', ''));
        if (mb_strlen($prefix) < 2) {
            return new JsonResponse([]);
        }

        return new JsonResponse($transactionRepo->topNamesByPrefix($account, $prefix, 2));
    }

    #[Route('/{id}/summary', name: 'summary', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function summary(Transaction $transaction, Request $request): Response
    {
        $this->denyAccessUnlessGranted('ACCOUNT_VIEW', $transaction->getAccount());

        // URL a la que volver tras eliminar desde el modal (conserva filtros/página)
        $redirect = (string) $request->query->get('redirect', '');
        if (!str_starts_with($redirect, '/')) {
            $redirect = null;
        }

        return $this->render('transaction/_summary.html.twig', [
            'tx' => $transaction,
            'canEdit' => $this->isGranted('ACCOUNT_EDIT', $transaction->getAccount()),
            'redirectUrl' => $redirect,
        ]);
    }

    #[Route('/{id}/delete', name: 'delete', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function delete(Transaction $transaction, Request $request): Response
    {
        $this->denyAccessUnlessGranted('ACCOUNT_EDIT', $transaction->getAccount());
        $accountId = $transaction->getAccount()->getId();

        if ($this->isCsrfTokenValid('delete' . $transaction->getId(), $request->request->get('_token'))) {
            $this->em->remove($transaction);
            $this->em->flush();
            $this->addFlash('success', 'Movimiento eliminado.');
        }

        $redirectUrl = $request->request->get('_redirect_url');
        if ($redirectUrl && str_starts_with($redirectUrl, '/')) {
            return $this->redirect($redirectUrl);
        }

        return $this->redirectToRoute('transaction_index', ['account' => $accountId]);
    }

    /**
     * Asigna una categoría (o la quita) a los movimientos seleccionados.
     *
     * Es la contrapartida del alta rápida: permite meter la tanda sin pararse a
     * categorizar y ordenarlo después en bloque, filtrando por «Sin categoría».
     */
    #[Route('/bulk-categorize', name: 'bulk_categorize', methods: ['POST'])]
    public function bulkCategorize(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('bulk_categorize', $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }

        $ids = $request->request->all('ids');
        $categoryId = (string) $request->request->get('category', '');
        $category = $categoryId !== '' ? $this->categoryRepo->find((int) $categoryId) : null;

        $updated = 0;

        foreach ($ids as $id) {
            $transaction = $this->transactionRepo->find((int) $id);
            if (!$transaction || !$this->isGranted('ACCOUNT_EDIT', $transaction->getAccount())) {
                continue;
            }

            if ($category !== null) {
                // Categoría de otra cuenta: solo llega con la petición manipulada,
                // porque el desplegable únicamente ofrece las de la cuenta actual.
                if ($category->getAccount()->getId() !== $transaction->getAccount()->getId()) {
                    continue;
                }
            }

            $transaction->setCategory($category);
            $updated++;
        }

        if ($updated > 0) {
            $this->em->flush();
        }

        $this->addFlash(
            $updated > 0 ? 'success' : 'error',
            $this->bulkCategorizeMessage($updated)
        );

        $redirectUrl = $request->request->get('_redirect_url');
        if ($redirectUrl && str_starts_with($redirectUrl, '/')) {
            return $this->redirect($redirectUrl);
        }

        return $this->redirectToRoute('transaction_index');
    }

    private function bulkCategorizeMessage(int $updated): string
    {
        return match ($updated) {
            0       => 'Ningún movimiento actualizado.',
            1       => '1 movimiento actualizado.',
            default => "$updated movimientos actualizados.",
        };
    }

    #[Route('/bulk-delete', name: 'bulk_delete', methods: ['POST'])]
    public function bulkDelete(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('bulk_delete', $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }

        $ids = $request->request->all('ids');
        $deleted = 0;

        foreach ($ids as $id) {
            $transaction = $this->transactionRepo->find((int) $id);
            if ($transaction && $this->isGranted('ACCOUNT_EDIT', $transaction->getAccount())) {
                $this->em->remove($transaction);
                $deleted++;
            }
        }

        if ($deleted > 0) {
            $this->em->flush();
            $this->addFlash('success', $deleted === 1 ? '1 movimiento eliminado.' : "$deleted movimientos eliminados.");
        }

        $redirectUrl = $request->request->get('_redirect_url');
        if ($redirectUrl && str_starts_with($redirectUrl, '/')) {
            return $this->redirect($redirectUrl);
        }

        return $this->redirectToRoute('transaction_index');
    }
}
