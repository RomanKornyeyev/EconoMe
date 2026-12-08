<?php

namespace App\Repository;

use App\Entity\Account;
use App\Entity\Budget;
use App\Entity\Category;
use App\Entity\RecurringTransaction;
use App\Entity\Transaction;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

class TransactionRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Transaction::class);
    }

    /**
     * Transacciones generadas a partir de una recurrente, ordenadas por fecha.
     *
     * @return Transaction[]
     */
    public function findByRecurringSource(RecurringTransaction $recurring): array
    {
        return $this->createQueryBuilder('t')
            ->where('t.recurringSource = :recurring')
            ->setParameter('recurring', $recurring)
            ->orderBy('t.date', 'ASC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Número de transacciones generadas por cada recurrente de una cuenta.
     *
     * @return array<int, int> [recurringId => count]
     */
    public function countByRecurringSourceForAccount(Account $account): array
    {
        $rows = $this->createQueryBuilder('t')
            ->select('IDENTITY(t.recurringSource) AS recurringId', 'COUNT(t.id) AS cnt')
            ->where('t.account = :account')
            ->andWhere('t.recurringSource IS NOT NULL')
            ->setParameter('account', $account)
            ->groupBy('t.recurringSource')
            ->getQuery()
            ->getResult();

        $counts = [];
        foreach ($rows as $row) {
            $counts[(int) $row['recurringId']] = (int) $row['cnt'];
        }

        return $counts;
    }

    /**
     * Borra todas las transacciones generadas por una recurrente.
     *
     * @return int Número de transacciones eliminadas
     */
    public function deleteByRecurringSource(RecurringTransaction $recurring): int
    {
        return $this->getEntityManager()
            ->createQuery('DELETE FROM App\Entity\Transaction t WHERE t.recurringSource = :recurring')
            ->setParameter('recurring', $recurring)
            ->execute();
    }

    /**
     * Balance de una cuenta: sum(income) - sum(expense).
     */
    public function calculateBalance(Account $account): string
    {
        $result = $this->createQueryBuilder('t')
            ->select(
                "SUM(CASE WHEN t.type = 'income' THEN t.amount ELSE 0 END) as totalIncome",
                "SUM(CASE WHEN t.type = 'expense' THEN t.amount ELSE 0 END) as totalExpense"
            )
            ->where('t.account = :account')
            ->setParameter('account', $account)
            ->getQuery()
            ->getSingleResult();

        $income = $result['totalIncome'] ?? '0';
        $expense = $result['totalExpense'] ?? '0';

        return bcsub($income, $expense, 2);
    }

    /**
     * Transacciones de una cuenta en un rango de fechas, ordenadas por fecha descendente.
     */
    public function findByAccountAndDateRange(
        Account $account,
        \DateTimeInterface $from,
        \DateTimeInterface $to
    ): array {
        return $this->createQueryBuilder('t')
            ->where('t.account = :account')
            ->andWhere('t.date >= :from')
            ->andWhere('t.date <= :to')
            ->setParameter('account', $account)
            ->setParameter('from', $from)
            ->setParameter('to', $to)
            ->orderBy('t.date', 'DESC')
            ->addOrderBy('t.createdAt', 'DESC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Gastos agrupados por categoría en un rango de fechas.
     * Para el gráfico donut del dashboard.
     */
    public function sumByCategory(
        Account $account,
        \DateTimeInterface $from,
        \DateTimeInterface $to,
        string $type = Transaction::TYPE_EXPENSE
    ): array {
        return $this->createQueryBuilder('t')
            ->select('c.id as categoryId', 'c.name as categoryName', 'c.color as categoryColor', 'SUM(t.amount) as total')
            ->leftJoin('t.category', 'c')
            ->where('t.account = :account')
            ->andWhere('t.type = :type')
            ->andWhere('t.date >= :from')
            ->andWhere('t.date <= :to')
            ->setParameter('account', $account)
            ->setParameter('type', $type)
            ->setParameter('from', $from)
            ->setParameter('to', $to)
            ->groupBy('c.id', 'c.name', 'c.color')
            ->orderBy('total', 'DESC')
            ->getQuery()
            ->getResult();
    }

    /**
     * Query filtrada para paginación con KnpPaginator.
     */
    private const SORT_FIELDS = [
        'date'     => 't.date',
        'name'     => 't.name',
        'amount'   => 'signedAmount',
        'type'     => 't.type',
        'category' => 'cat.name',
    ];

    public function findByFiltersQuery(
        Account $account,
        ?\DateTimeInterface $dateFrom = null,
        ?\DateTimeInterface $dateTo = null,
        ?string $type = null,
        ?int $categoryId = null,
        bool $noCategory = false,
        ?string $search = null,
        string $sortField = 'date',
        string $sortDir = 'desc',
        ?float $amountFrom = null,
        ?float $amountTo = null,
    ): \Doctrine\ORM\QueryBuilder {
        $sortDir = strtoupper($sortDir) === 'ASC' ? 'ASC' : 'DESC';
        $sortCol = self::SORT_FIELDS[$sortField] ?? 't.date';

        $qb = $this->createQueryBuilder('t')
            ->addSelect("CASE WHEN t.type = 'expense' THEN (-1 * t.amount) ELSE t.amount END AS HIDDEN signedAmount")
            ->leftJoin('t.category', 'cat')
            ->where('t.account = :account')
            ->setParameter('account', $account)
            ->orderBy($sortCol, $sortDir)
            ->addOrderBy('t.date', 'DESC')
            ->addOrderBy('t.createdAt', 'DESC');

        if ($dateFrom) {
            $qb->andWhere('t.date >= :dateFrom')
               ->setParameter('dateFrom', $dateFrom);
        }
        if ($dateTo) {
            $qb->andWhere('t.date <= :dateTo')
               ->setParameter('dateTo', $dateTo);
        }

        if ($type) {
            $qb->andWhere('t.type = :type')
               ->setParameter('type', $type);
        }

        if ($noCategory) {
            $qb->andWhere('t.category IS NULL');
        } elseif ($categoryId) {
            $qb->andWhere('t.category = :cat')
               ->setParameter('cat', $categoryId);
        }

        if ($search !== null) {
            // Paréntesis obligatorios: andWhere une con AND, que liga más fuerte que OR
            $qb->andWhere('(LOWER(t.name) LIKE LOWER(:search) OR LOWER(t.description) LIKE LOWER(:search))')
               ->setParameter('search', '%' . $search . '%');
        }

        if ($amountFrom !== null || $amountTo !== null) {
            $qb->setParameter('expenseType', Transaction::TYPE_EXPENSE);
        }

        if ($amountFrom !== null) {
            $qb->andWhere('CASE WHEN t.type = :expenseType THEN (-1 * t.amount) ELSE t.amount END >= :amountFrom')
               ->setParameter('amountFrom', $amountFrom);
        }

        if ($amountTo !== null) {
            $qb->andWhere('CASE WHEN t.type = :expenseType THEN (-1 * t.amount) ELSE t.amount END <= :amountTo')
               ->setParameter('amountTo', $amountTo);
        }

        return $qb;
    }

    /**
     * Categorías usadas históricamente en movimientos con un nombre dado,
     * dentro de una cuenta y tipo (gasto/ingreso), ordenadas por frecuencia
     * y, a igualdad, por uso más reciente.
     *
     * Es el motor de la sugerencia de categoría al insertar: "qué categoría
     * sueles ponerle a los movimientos que se llaman así". Se agrupa por
     * categoría y se ordena por COUNT desc (la más frecuente gana a un desliz
     * puntual) y MAX(date) desc como desempate.
     *
     * La comparación del nombre es exacta a nivel SQL, pero la collation por
     * defecto de MySQL (utf8mb4_..._ai_ci) la hace insensible a mayúsculas y
     * acentos, así que "Mercadona" == "mercadóna" sin normalizar en PHP.
     *
     * Se excluyen los movimientos sin categoría: no tiene sentido sugerir
     * "sin categoría".
     *
     * @return array<int, array{categoryId: int, cnt: int, lastDate: string}>
     *         Filas ordenadas de mejor a peor candidata.
     */
    public function topCategoriesByName(
        Account $account,
        string $name,
        string $type,
        int $limit = 5,
    ): array {
        $rows = $this->createQueryBuilder('t')
            ->select('IDENTITY(t.category) AS categoryId', 'COUNT(t.id) AS cnt', 'MAX(t.date) AS lastDate')
            ->where('t.account = :account')
            ->andWhere('t.type = :type')
            ->andWhere('t.name = :name')
            ->andWhere('t.category IS NOT NULL')
            ->setParameter('account', $account)
            ->setParameter('type', $type)
            ->setParameter('name', $name)
            ->groupBy('t.category')
            ->orderBy('cnt', 'DESC')
            ->addOrderBy('lastDate', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return array_map(fn (array $r) => [
            'categoryId' => (int) $r['categoryId'],
            'cnt'        => (int) $r['cnt'],
            'lastDate'   => (string) $r['lastDate'],
        ], $rows);
    }

    /**
     * Nombres de movimientos de la cuenta que empiezan por `$prefix`, para
     * sugerirlos al escribir el nombre de uno nuevo. Los más usados primero y,
     * a igualdad, los más recientes.
     *
     * Como en {@see topCategoriesByName}, la collation de MySQL hace el trabajo
     * de normalizar: el GROUP BY junta "alcampo", "Alcampo" y "ALCAMPO" en una
     * sola fila (con una de esas grafías, la que MySQL elija), y el `<>` deja
     * fuera el nombre que ya está escrito, que no tiene nada que sugerir.
     *
     * @return list<string>
     */
    public function topNamesByPrefix(Account $account, string $prefix, int $limit): array
    {
        $rows = $this->createQueryBuilder('t')
            ->select('t.name AS name', 'COUNT(t.id) AS HIDDEN cnt', 'MAX(t.date) AS HIDDEN lastDate')
            ->where('t.account = :account')
            ->andWhere('t.name LIKE :prefix')
            ->andWhere('t.name <> :typed')
            ->setParameter('account', $account)
            // Los comodines de LIKE que escriba el usuario se buscan como texto
            ->setParameter('prefix', addcslashes($prefix, '%_\\') . '%')
            ->setParameter('typed', $prefix)
            ->groupBy('t.name')
            ->orderBy('cnt', 'DESC')
            ->addOrderBy('lastDate', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getScalarResult();

        return array_column($rows, 'name');
    }

    /**
     * Nº de movimientos de cada categoría de la cuenta por tipo (gasto/ingreso),
     * en todo el historial.
     *
     * Las categorías no tienen tipo propio: el tipo es del movimiento, y una
     * misma categoría puede tener gastos e ingresos. Las que aún no tienen
     * movimientos no aparecen.
     *
     * @return array<int, array{expense: int, income: int}> id de categoría => conteos
     */
    public function countByCategoryAndType(Account $account): array
    {
        $rows = $this->createQueryBuilder('t')
            ->select('IDENTITY(t.category) AS categoryId', 't.type AS type', 'COUNT(t.id) AS cnt')
            ->where('t.account = :account')
            ->andWhere('t.category IS NOT NULL')
            ->setParameter('account', $account)
            ->groupBy('t.category', 't.type')
            ->getQuery()
            ->getArrayResult();

        $counts = [];
        foreach ($rows as $row) {
            $id = (int) $row['categoryId'];
            $counts[$id] ??= [Transaction::TYPE_EXPENSE => 0, Transaction::TYPE_INCOME => 0];
            $counts[$id][$row['type']] = (int) $row['cnt'];
        }

        return $counts;
    }

    /**
     * Importe total y nº de movimientos de una categoría por tipo en un rango de
     * fechas. Para el resumen de la categoría («Este mes»).
     *
     * @return array<string, array{total: string, count: int}> tipo => totales;
     *         los tipos sin movimientos en el rango no aparecen
     */
    public function totalsByTypeForCategory(Category $category, \DateTimeInterface $from, \DateTimeInterface $to): array
    {
        $rows = $this->createQueryBuilder('t')
            ->select('t.type AS type', 'SUM(t.amount) AS total', 'COUNT(t.id) AS cnt')
            ->where('t.category = :category')
            ->andWhere('t.date >= :from')
            ->andWhere('t.date <= :to')
            ->setParameter('category', $category)
            ->setParameter('from', $from)
            ->setParameter('to', $to)
            ->groupBy('t.type')
            ->getQuery()
            ->getArrayResult();

        $totals = [];
        foreach ($rows as $row) {
            $totals[$row['type']] = ['total' => (string) $row['total'], 'count' => (int) $row['cnt']];
        }

        return $totals;
    }

    /**
     * Últimos movimientos de una categoría, del más reciente al más antiguo.
     *
     * @return Transaction[]
     */
    public function findLatestByCategory(Category $category, int $limit): array
    {
        return $this->createQueryBuilder('t')
            ->where('t.category = :category')
            ->setParameter('category', $category)
            ->orderBy('t.date', 'DESC')
            ->addOrderBy('t.id', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    /**
     * Movimientos que cuentan en un presupuesto entre dos fechas (la pestaña
     * «Movimientos» de su detalle): los de su tipo y, si no es de toda la cuenta,
     * de su categoría. Es el criterio de BudgetEvaluator, y el mismo filtro que
     * pone budget_transactions en la lista de movimientos.
     *
     * @return array{count: int, latest: list<Transaction>} cuántos hay y los
     *         `limit` más recientes, del más reciente al más antiguo
     */
    public function forBudget(Budget $budget, \DateTimeInterface $from, \DateTimeInterface $to, int $limit): array
    {
        $query = $this->createQueryBuilder('t')
            ->where('t.account = :account')
            ->andWhere('t.type = :type')
            ->andWhere('t.date >= :from')
            ->andWhere('t.date <= :to')
            ->setParameter('account', $budget->getAccount())
            ->setParameter('type', $budget->getType())
            ->setParameter('from', $from)
            ->setParameter('to', $to);
        if (!$budget->isAccountWide()) {
            $query->andWhere('t.category = :category')->setParameter('category', $budget->getCategory());
        }

        $count = (int) (clone $query)->select('COUNT(t.id)')->getQuery()->getSingleScalarResult();
        $latest = $count === 0 ? [] : $query
            ->orderBy('t.date', 'DESC')
            ->addOrderBy('t.id', 'DESC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return ['count' => $count, 'latest' => $latest];
    }

    /**
     * Meses distintos (1-12) en los que hay transacciones para una cuenta y año dados.
     */
    public function findMonthsWithTransactions(Account $account, int $year): array
    {
        $result = $this->createQueryBuilder('t')
            ->select('SUBSTRING(t.date, 6, 2) as mo')
            ->where('t.account = :account')
            ->andWhere('SUBSTRING(t.date, 1, 4) = :year')
            ->setParameter('account', $account)
            ->setParameter('year', (string)$year)
            ->groupBy('mo')
            ->orderBy('mo', 'ASC')
            ->getQuery()
            ->getResult();

        return array_map(fn($r) => (int)$r['mo'], $result);
    }

    /**
     * Años distintos en los que hay transacciones para una cuenta.
     */
    public function findYearsWithTransactions(Account $account): array
    {
        $result = $this->createQueryBuilder('t')
            ->select('SUBSTRING(t.date, 1, 4) as yr')
            ->where('t.account = :account')
            ->setParameter('account', $account)
            ->groupBy('yr')
            ->orderBy('yr', 'DESC')
            ->getQuery()
            ->getResult();

        return array_map(fn($r) => (int)$r['yr'], $result);
    }

    /**
     * Totales por día, categoría y tipo en un rango: los datos de la evaluación
     * de presupuestos (BudgetEvaluator), que los reparte en periodos en PHP.
     *
     * Una sola consulta para todos los presupuestos de la cuenta, en vez de una
     * por presupuesto y periodo. Y agregar en PHP es más sencillo que pelear con
     * funciones de fecha en DQL, que no trae YEAR() ni WEEK(): una cuenta personal
     * tiene pocos miles de movimientos al año.
     *
     * @return list<array{categoryId: ?int, type: string, date: string, total: string, recurring: string}>
     *         recurring: la parte que viene de recurrentes (recurringSource)
     */
    public function dailyTotalsByCategory(Account $account, \DateTimeInterface $from, \DateTimeInterface $to): array
    {
        $rows = $this->createQueryBuilder('t')
            ->select(
                'IDENTITY(t.category) AS categoryId',
                't.type AS type',
                't.date AS date',
                'SUM(t.amount) AS total',
                'SUM(CASE WHEN t.recurringSource IS NOT NULL THEN t.amount ELSE 0 END) AS recurring',
            )
            ->where('t.account = :account')
            ->andWhere('t.date >= :from')
            ->andWhere('t.date <= :to')
            ->setParameter('account', $account)
            ->setParameter('from', $from)
            ->setParameter('to', $to)
            ->groupBy('t.category')
            ->addGroupBy('t.type')
            ->addGroupBy('t.date')
            ->getQuery()
            ->getResult();

        return array_map(fn (array $row) => [
            'categoryId' => $row['categoryId'] !== null ? (int) $row['categoryId'] : null,
            'type'       => $row['type'],
            'date'       => $row['date'] instanceof \DateTimeInterface ? $row['date']->format('Y-m-d') : substr((string) $row['date'], 0, 10),
            'total'      => (string) $row['total'],
            'recurring'  => (string) $row['recurring'],
        ], $rows);
    }

    /**
     * Totales mensuales (income y expense) para un año dado.
     * Para el gráfico de barras del dashboard.
     */
    public function monthlyTotals(Account $account, int $year): array
    {
        return $this->createQueryBuilder('t')
            ->select(
                "SUBSTRING(t.date, 6, 2) as month",
                "SUM(CASE WHEN t.type = 'income' THEN t.amount ELSE 0 END) as totalIncome",
                "SUM(CASE WHEN t.type = 'expense' THEN t.amount ELSE 0 END) as totalExpense"
            )
            ->where('t.account = :account')
            ->andWhere('SUBSTRING(t.date, 1, 4) = :year')
            ->setParameter('account', $account)
            ->setParameter('year', (string)$year)
            ->groupBy('month')
            ->orderBy('month', 'ASC')
            ->getQuery()
            ->getResult();
    }
}
