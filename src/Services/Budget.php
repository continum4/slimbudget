<?php
declare(strict_types=1);

namespace App\Services;

use App\Database;

/** Monthly budget rules: estimates, spending, bills and installment plans. */
final class Budget
{
    public function __construct(private Database $db)
    {
    }

    /**
     * Installment of a plan in one month: equal payments rounded to cents, and the last month takes what rounding left,
     * so the payments add up to the total. installmentSql() is the same rule for the queries.
     */
    public static function installment(float $total, int $count, bool $last): float
    {
        $regular = round($total / $count, 2);
        return $last ? round($total - $regular * ($count - 1), 2) : $regular;
    }

    /** What is left to pay of a plan after $left payments remain. */
    public static function planBalance(float $total, int $count, int $left): float
    {
        return $left > 0 ? round($total - round($total / $count, 2) * ($count - $left), 2) : 0.0;
    }

    /** SQL for installment() of plan alias $p in the month given by the placeholder or column $month. */
    private static function installmentSql(string $p, string $month): string
    {
        $regular = "ROUND($p.total_amount / $p.installments, 2)";
        return "IF($month = $p.end_month, $p.total_amount - $regular * ($p.installments - 1), $regular)";
    }

    public function month(string $ym): ?array
    {
        return $this->db->row('SELECT * FROM months WHERE ym=?', [$ym]);
    }

    /** Month id. A new month copies the previous estimates and salary, and gets the recurring bills. */
    public function ensureMonth(string $ym): int
    {
        if ($month = $this->month($ym)) {
            return (int) $month['id'];
        }
        return $this->db->transaction(function () use ($ym): int {
            $id = $this->db->insert('months', ['ym' => $ym]);
            $previous = (int) ($this->db->value('SELECT id FROM months WHERE ym<? ORDER BY ym DESC LIMIT 1', [$ym]) ?: 0);
            $this->db->run(
                'INSERT INTO estimates (month_id, category_id, mode, amount)
                 SELECT ?, c.id, COALESCE(e.mode, c.mode), COALESCE(e.amount, 0)
                 FROM categories c LEFT JOIN estimates e ON e.category_id=c.id AND e.month_id=? WHERE c.active=1',
                [$id, $previous]
            );
            $this->db->run(
                "INSERT INTO incomes (month_id, kind, description, amount)
                 SELECT ?, kind, description, amount FROM incomes WHERE month_id=? AND kind='salary'",
                [$id, $previous]
            );
            $this->generateBills($ym, $id);
            return $id;
        });
    }

    /** Adds the recurring bills the month does not have yet; returns how many. */
    public function generateBills(string $ym, int $monthId): int
    {
        $missing = $this->db->all(
            'SELECT * FROM bill_templates t WHERE active=1 AND NOT EXISTS (SELECT 1 FROM bills b WHERE b.month_id=? AND b.template_id=t.id)',
            [$monthId]
        );
        foreach ($missing as $t) {
            $this->db->insert('bills', [
                'month_id' => $monthId, 'template_id' => $t['id'], 'name' => $t['name'], 'due_on' => Month::date($ym, (int) $t['day']),
                'amount' => $t['amount'], 'category_id' => $t['category_id'], 'group_id' => $t['group_id'],
            ]);
        }
        return count($missing);
    }

    /**
     * Carries the changes of a recurring bill, given as it was before them, to its bills of the current month on.
     * An amount or due date changed by hand in one of those months stays; earlier months keep what they had.
     */
    public function followTemplate(array $before): void
    {
        $template = $this->db->row('SELECT * FROM bill_templates WHERE id=?', [$before['id']]);
        $bills = $this->db->all('SELECT b.id, b.amount, b.due_on, m.ym FROM bills b JOIN months m ON m.id = b.month_id WHERE b.template_id=? AND m.ym>=?', [$template['id'], Month::current()]);
        foreach ($bills as $bill) {
            $fields = ['name' => $template['name'], 'category_id' => $template['category_id'], 'group_id' => $template['group_id']];
            if ((float) $bill['amount'] == (float) $before['amount']) {
                $fields['amount'] = $template['amount'];
            }
            if ($bill['due_on'] === Month::date($bill['ym'], (int) $before['day'])) {
                $fields['due_on'] = Month::date($bill['ym'], (int) $template['day']);
            }
            $this->db->update('bills', (int) $bill['id'], $fields);
        }
        $this->syncCardBills();
    }

    /** Estimated, paid and balance by group and category, plus the balance of the month. */
    public function summary(string $ym): array
    {
        $id = (int) ($this->month($ym)['id'] ?? 0);
        $debts = [];
        foreach ($this->debts($ym) as $debt) {
            $debts[$debt['category_id']] = ($debts[$debt['category_id']] ?? 0.0) + $debt['share'];
        }
        // A category with a debt to set aside stays listed even if it was deactivated
        $withDebt = implode(',', array_map('intval', array_keys(array_filter($debts))));
        $rows = $this->db->all(
            "SELECT g.id group_id, g.name group_name, g.icon group_icon, c.id category_id, c.name, COALESCE(e.mode, c.mode) mode,
                    COALESCE(x.paid, 0) paid,
                    CASE COALESCE(e.mode, c.mode)
                      WHEN 'auto' THEN COALESCE(x.paid, 0)
                      WHEN 'installments' THEN COALESCE(d.installment, 0)
                      ELSE COALESCE(e.amount, 0) END estimated
             FROM categories c
             JOIN category_groups g ON g.id = c.group_id
             LEFT JOIN estimates e ON e.category_id = c.id AND e.month_id = ?
             LEFT JOIN (SELECT category_id, SUM(amount) paid FROM expenses WHERE month_id = ? GROUP BY category_id) x ON x.category_id = c.id
             LEFT JOIN (SELECT k.category_id, SUM(" . self::installmentSql('p', '?') . ") installment
                        FROM installment_plans p JOIN cards k ON k.id = p.card_id
                        WHERE p.start_month <= ? AND p.end_month >= ? GROUP BY k.category_id) d ON d.category_id = c.id
             WHERE c.active = 1 OR e.category_id IS NOT NULL OR x.paid IS NOT NULL" . ($withDebt !== '' ? " OR c.id IN ($withDebt)" : '') . "
             ORDER BY g.name, c.name",
            [$id, $id, $ym, $ym, $ym]
        );
        $groups = [];
        $estimated = $paid = 0.0;
        foreach ($rows as $row) {
            // Supplier debts budget what to set aside this month in the categories that follow installments
            $row['estimated'] = round((float) $row['estimated'] + ($row['mode'] === 'installments' ? $debts[$row['category_id']] ?? 0.0 : 0.0), 2);
            $row['paid'] = round((float) $row['paid'], 2);
            $key = $row['group_id'];
            $groups[$key] ??= ['id' => $key, 'name' => $row['group_name'], 'icon' => $row['group_icon'], 'categories' => [], 'estimated' => 0.0, 'paid' => 0.0];
            $groups[$key]['categories'][] = $row + ['balance' => round($row['estimated'] - $row['paid'], 2)];
            $groups[$key]['estimated'] = round($groups[$key]['estimated'] + $row['estimated'], 2);
            $groups[$key]['paid'] = round($groups[$key]['paid'] + $row['paid'], 2);
            $estimated += $row['estimated'];
            $paid += $row['paid'];
        }
        foreach ($groups as $key => $group) {
            $groups[$key]['balance'] = round($group['estimated'] - $group['paid'], 2);
            $groups[$key]['status'] = self::status($group['estimated'], $group['paid']);
        }

        $incomes = $this->db->all('SELECT * FROM incomes WHERE month_id=? ORDER BY kind, id', [$id]);
        $bySpending = $this->db->all(
            'SELECT p.name, SUM(x.amount) amount FROM expenses x JOIN people p ON p.id=x.person_id
             WHERE x.month_id=? AND p.spending_is_income=1 GROUP BY p.id, p.name',
            [$id]
        );
        $income = array_sum(array_column($incomes, 'amount')) + array_sum(array_column($bySpending, 'amount'));

        return [
            'open' => $id > 0,
            'groups' => array_values($groups),
            'estimated' => round($estimated, 2),
            'paid' => round($paid, 2),
            'difference' => round($estimated - $paid, 2),
            'status' => self::status($estimated, $paid),
            'incomes' => $incomes,
            'incomes_by_spending' => $bySpending,
            'total_income' => round($income, 2),
            'balance' => round($income - $paid, 2),
        ];
    }

    /** @return array{level:string,icon:string,key:string,percent:?string} */
    public static function status(float $estimated, float $paid): array
    {
        $estimated = round($estimated, 2);
        $paid = round($paid, 2);
        if ($estimated == 0) {
            return $paid == 0
                ? ['level' => 'idle', 'icon' => '○', 'key' => 'unused', 'percent' => null]
                : ['level' => 'critical', 'icon' => '▲', 'key' => 'no_budget', 'percent' => null];
        }
        if ($paid == 0) {
            return ['level' => 'warn', 'icon' => '◔', 'key' => 'no_records', 'percent' => null];
        }
        $percent = $paid / $estimated * 100;
        // 100.2% is not rounded to 100%: it would look exact when it is already over
        $decimals = $paid != $estimated && round($percent) == 100 ? 1 : 0;
        $over = $paid > $estimated;
        return ['level' => $over ? 'critical' : 'good', 'icon' => $over ? '▲' : '✓', 'key' => 'used', 'percent' => number_format($percent, $decimals)];
    }

    /**
     * A card bill is one in the debt category of a card. From the current month on, its amount is what the installments
     * of those cards add up to in its month; earlier months keep the amount they had when they ended.
     */
    public function syncCardBills(): void
    {
        $this->db->run(
            'UPDATE bills b JOIN months m ON m.id = b.month_id
             SET b.amount = (SELECT COALESCE(SUM(' . self::installmentSql('p', 'm.ym') . '), 0)
                             FROM installment_plans p JOIN cards k ON k.id = p.card_id
                             WHERE k.category_id = b.category_id AND p.start_month <= m.ym AND p.end_month >= m.ym)
             WHERE m.ym >= ? AND b.group_id IS NULL AND b.category_id IN (SELECT category_id FROM cards WHERE category_id IS NOT NULL)',
            [Month::current()]
        );
    }

    /** Bills of $ym with what was paid and their status; with $only, just that bill (if it is in $ym). */
    public function bills(string $ym, ?int $only = null): array
    {
        $this->syncCardBills();
        $rows = $this->db->all(
            'SELECT b.*, m.ym, c.name category, g.name group_name,
                    (SELECT GROUP_CONCAT(k.name ORDER BY k.name SEPARATOR \', \') FROM cards k WHERE k.category_id = b.category_id) cards,
                    COALESCE((SELECT SUM(x.amount) FROM expenses x WHERE x.bill_id = b.id), 0) linked,
                    CASE WHEN b.group_id IS NULL THEN 0 ELSE COALESCE((SELECT SUM(x.amount) FROM expenses x JOIN categories k ON k.id = x.category_id
                         WHERE x.month_id = b.month_id AND k.group_id = b.group_id), 0) END group_spent
             FROM bills b JOIN months m ON m.id = b.month_id
             LEFT JOIN categories c ON c.id = b.category_id LEFT JOIN category_groups g ON g.id = b.group_id
             WHERE m.ym = ?' . ($only !== null ? ' AND b.id = ?' : '') . ' ORDER BY b.due_on, b.name',
            $only !== null ? [$ym, $only] : [$ym]
        );
        foreach ($rows as &$bill) {
            // Same rule as syncCardBills(): the amount of a card bill is calculated, not typed
            $bill['from_cards'] = $bill['group_id'] === null && $bill['cards'] !== null && $bill['ym'] >= Month::current();
            $bill['paid'] = round($bill['group_id'] ? (float) $bill['group_spent'] : (float) $bill['linked'] + (float) $bill['unlinked_payment'], 2);
            $bill['remaining'] = round(max(0, (float) $bill['amount'] - $bill['paid']), 2);
            $bill['status'] = match (true) {
                (float) $bill['amount'] == 0 => 'no_charge',
                $bill['remaining'] == 0 => 'paid',
                $bill['due_on'] < date('Y-m-d') => 'overdue',
                $bill['paid'] > 0 => 'partial',
                default => 'pending',
            };
        }
        return $rows;
    }

    /**
     * Installment plans. "left" and "balance" count the payments from $ym on, so this month's is still owed, as a card bill asks;
     * "balance_after" is what is left once this month's is paid.
     */
    public function plans(string $ym): array
    {
        $plans = $this->db->all(
            "SELECT p.*, k.name card, ROUND(p.total_amount / p.installments, 2) installment,
                    (p.start_month <= ? AND p.end_month >= ?) active_now,
                    CASE WHEN p.settled = 1 THEN 0
                         ELSE LEAST(p.installments, GREATEST(0, PERIOD_DIFF(REPLACE(p.end_month,'-',''), REPLACE(?,'-','')))) END left_after
             FROM installment_plans p JOIN cards k ON k.id = p.card_id
             ORDER BY p.end_month, k.name, p.concept",
            [$ym, $ym, $ym]
        );
        foreach ($plans as &$plan) {
            [$total, $count, $after] = [(float) $plan['total_amount'], (int) $plan['installments'], (int) $plan['left_after']];
            $plan['left_count'] = $plan['settled'] ? 0 : min($count, $after + ($plan['active_now'] ? 1 : 0));
            $plan['balance'] = self::planBalance($total, $count, $plan['left_count']);
            $plan['balance_after'] = self::planBalance($total, $count, $after);
        }
        return $plans;
    }

    /** Supplier debts with what was paid, the balance, its status and what to set aside in $ym; with $only, just that debt. */
    public function debts(string $ym, ?int $only = null): array
    {
        $current = Month::current();
        $paid = [];
        $rows = $this->db->all(
            'SELECT x.debt_id, m.ym, SUM(x.amount) amount FROM expenses x JOIN months m ON m.id = x.month_id
             WHERE ' . ($only !== null ? 'x.debt_id = ?' : 'x.debt_id IS NOT NULL') . ' GROUP BY x.debt_id, m.ym',
            $only !== null ? [$only] : []
        );
        foreach ($rows as $row) {
            $paid[$row['debt_id']][$row['ym']] = (float) $row['amount'];
        }
        $debts = $this->db->all(
            'SELECT d.*, c.name category FROM debts d JOIN categories c ON c.id = d.category_id' . ($only !== null ? ' WHERE d.id = ?' : '') . ' ORDER BY d.due_on, d.concept',
            $only !== null ? [$only] : []
        );
        foreach ($debts as &$debt) {
            $payments = $paid[$debt['id']] ?? [];
            $total = (float) $debt['total_amount'];
            $debt['first_month'] = self::debtStart($debt['purchased_on'], $debt['due_on'], $debt['start_month']);
            $debt['months'] = Month::diff($debt['first_month'], substr($debt['due_on'], 0, 7)) + 1;
            $plan = self::debtPlan($total, $debt['first_month'], substr($debt['due_on'], 0, 7), $payments, $current);
            $debt['plan'] = $plan;
            $debt['paid'] = round(array_sum($payments), 2);
            $debt['balance'] = round(max(0, $total - $debt['paid']), 2);
            $debt['share'] = $plan[$ym] ?? 0.0;
            $debt['pending'] = round(max(0, min($debt['balance'], $debt['share'] - ($payments[$ym] ?? 0.0))), 2);
            // Past months: what was really left. From now on: what the suggested amounts leave
            $debt['balance_after'] = round($ym < $current
                ? max(0, $total - array_sum(array_filter($payments, static fn (string $m): bool => $m <= $ym, ARRAY_FILTER_USE_KEY)))
                : array_sum(array_filter($plan, static fn (string $m): bool => $m > $ym, ARRAY_FILTER_USE_KEY)), 2);
            $debt['status'] = match (true) {
                $debt['balance'] == 0 => 'paid',
                $debt['due_on'] < date('Y-m-d') => 'overdue',
                $debt['paid'] > 0 => 'partial',
                default => 'pending',
            };
        }
        return $debts;
    }

    /**
     * First month to set aside for a debt: the one chosen, or else the one after the purchase
     * (the due month if it is due the month it was bought).
     */
    public static function debtStart(string $purchasedOn, string $dueOn, ?string $startMonth = null): string
    {
        return $startMonth ?? min(Month::add(substr($purchasedOn, 0, 7), 1), substr($dueOn, 0, 7));
    }

    /**
     * What to set aside each month for a debt paid in free amounts. Months before $current or $first count what was really paid,
     * so the plan never adds up to more than the debt. From $current on, the balance not yet paid nor already recorded
     * for a later month is split evenly over the months left up to the due month, or asked all at once past due.
     *
     * @param array<string,float> $paid payments by month, inside or outside the purchase–due window
     * @return array<string,float> amount by month, from the first purchase or payment month to the last of due, $current or payments
     */
    public static function debtPlan(float $total, string $first, string $due, array $paid, string $current): array
    {
        ksort($paid);
        $months = array_keys($paid);
        $from = min($first, $months[0] ?? $first);
        $to = max($due, $current, end($months) ?: $due);
        $balance = $total - array_sum(array_filter($paid, static fn (string $m): bool => $m < $current, ARRAY_FILTER_USE_KEY));
        $plan = [];
        for ($m = $from; $m <= $to; $m = Month::add($m, 1)) {
            // Closed months, and months before the first one to set aside, count only what was paid
            if ($m < $current || $m < $first) {
                $plan[$m] = round($paid[$m] ?? 0.0, 2);
                $balance -= $m < $current ? 0.0 : $paid[$m] ?? 0.0;
                continue;
            }
            $later = array_sum(array_filter($paid, static fn (string $k): bool => $k > $m, ARRAY_FILTER_USE_KEY));
            $share = max(0.0, $balance - $later) / max(1, Month::diff($m, $due) + 1);
            $plan[$m] = round($share, 2);
            $balance -= max($paid[$m] ?? 0.0, $share);
        }
        return $plan;
    }

    /**
     * Locks a debt until the transaction ends and returns it with its balance, leaving out one payment when it is being edited.
     * Call it inside a transaction so two payments at once cannot both fit in the same balance.
     */
    public function lockDebt(int $id, int $exceptExpense = 0): ?array
    {
        $debt = $this->db->row('SELECT * FROM debts WHERE id=? FOR UPDATE', [$id]);
        if ($debt !== null) {
            $paid = (float) $this->db->value('SELECT COALESCE(SUM(amount),0) FROM expenses WHERE debt_id=? AND id<>?', [$id, $exceptExpense]);
            $debt['paid'] = round($paid, 2);
            $debt['balance'] = round(max(0, (float) $debt['total_amount'] - $paid), 2);
        }
        return $debt;
    }

    /**
     * What each card charges in $ym: regular purchases of its statement plus the installments of the month.
     * Informative only: purchases already count as expenses, and installments as debt.
     */
    public function cardStatements(string $ym): array
    {
        $list = [];
        $cycles = [];
        foreach ($this->db->all('SELECT * FROM card_cycles ORDER BY card_id, from_month') as $cycle) {
            $cycles[$cycle['card_id']][] = $cycle;
        }
        foreach ($this->db->all('SELECT * FROM cards ORDER BY name') as $card) {
            $period = (new CardCycles($cycles[$card['id']] ?? []))->period($ym);
            $regular = $period ? round((float) $this->db->value('SELECT COALESCE(SUM(amount),0) FROM expenses WHERE card_id=? AND spent_on BETWEEN ? AND ?', [$card['id'], $period['from'], $period['to']]), 2) : 0.0;
            $installments = round((float) $this->db->value(
                'SELECT COALESCE(SUM(' . self::installmentSql('p', '?') . '),0) FROM installment_plans p WHERE p.card_id=? AND p.start_month<=? AND p.end_month>=?',
                [$ym, $card['id'], $ym, $ym]
            ), 2);
            if ($regular == 0 && $installments == 0) {
                continue;
            }
            $list[] = [
                'id' => $card['id'], 'name' => $card['name'], 'from' => $period['from'] ?? null, 'to' => $period['to'] ?? null, 'due_on' => $period['due_on'] ?? null,
                'regular' => $regular, 'installments' => $installments, 'total' => round($regular + $installments, 2),
                'still_open' => $period !== null && $period['to'] >= date('Y-m-d'),
            ];
        }
        return $list;
    }

    /** Sum of active installments, and of what to set aside for supplier debts, per month starting at $ym. */
    public function projection(string $ym, int $months = 18): array
    {
        $plans = array_column($this->debts($ym), 'plan');
        $list = [];
        for ($i = 0; $i < $months; $i++) {
            $month = Month::add($ym, $i);
            $list[] = ['ym' => $month, 'amount' => (float) $this->db->value(
                'SELECT COALESCE(SUM(' . self::installmentSql('p', '?') . '),0) FROM installment_plans p WHERE p.start_month<=? AND p.end_month>=?',
                [$month, $month, $month]
            ), 'debts' => round(array_sum(array_map(static fn (array $plan): float => $plan[$month] ?? 0.0, $plans)), 2)];
        }
        return $list;
    }
}
