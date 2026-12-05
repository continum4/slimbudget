<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Services\Input;
use App\Services\Month;
use App\Services\ValidationError;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Exception\HttpNotFoundException;

/** Supplier debts: bought now, paid in free amounts until a due date. Each payment is an expense. */
final class DebtController extends Controller
{
    /** Months to pay when no due date is given. */
    public const TERM = 3;

    private function debt(Request $request, string $id): array
    {
        return $this->budget->debts(Month::current(), (int) $id)[0] ?? throw new HttpNotFoundException($request);
    }

    private function fields(Input $in, bool $dueRequired): array
    {
        $fields = [
            'concept' => $in->text('concept', $this->t('debts.concept'), 120),
            'supplier' => $in->text('supplier', $this->t('debts.supplier'), 80, false),
            'category_id' => $in->id('category_id', $this->t('fields.category')),
            'total_amount' => $in->amount('total_amount', $this->t('debts.total')),
            'purchased_on' => $in->date('purchased_on', $this->t('debts.purchased_on')),
            'start_month' => $in->raw('start_month') === '' ? null : $in->month('start_month', $this->t('debts.start_month')),
            'due_on' => $in->date('due_on', $this->t('debts.due_on'), $dueRequired),
        ];
        $bought = substr($fields['purchased_on'], 0, 7);
        // TERM months from the first one to set aside, on the purchase day, clamped: Nov 30 gives Feb 28, not Mar 2
        $fields['due_on'] ??= Month::date(Month::add($fields['start_month'] ?? Month::add($bought, 1), self::TERM - 1), (int) substr($fields['purchased_on'], 8, 2));
        if ($fields['due_on'] < $fields['purchased_on']) {
            throw new ValidationError($this->t('debts.bad_range'));
        }
        if ($fields['start_month'] !== null && ($fields['start_month'] < $bought || $fields['start_month'] > substr($fields['due_on'], 0, 7))) {
            throw new ValidationError($this->t('debts.bad_start'));
        }
        return $fields;
    }

    public function create(Request $request, Response $response, array $args): Response
    {
        $url = "/months/{$args['ym']}/installments";
        return $this->attempt($request, $response, "$url#new-debt", function (Input $in) use ($url): string {
            $fields = $this->fields($in, false);
            $this->db->insert('debts', $fields);
            $this->notice('good', 'debts.saved', ['concept' => $fields['concept']]);
            return "$url#debts";
        });
    }

    public function show(Request $request, Response $response, array $args): Response
    {
        $debt = $this->debt($request, $args['id']);
        return $this->render($response, 'debt.twig', [
            'ym' => Month::current(), 'debt' => $debt, 'term' => self::TERM,
            'categories' => $this->categories((int) $debt['category_id']), 'people' => $this->options('people'), 'cards' => $this->options('cards'),
            'default_person' => $request->getAttribute('user')['person_id'], 'merchants' => $this->merchants(),
            'payments' => $this->db->all('SELECT x.id, x.spent_on, x.description, x.amount, x.created_by, p.name person FROM expenses x JOIN people p ON p.id=x.person_id WHERE x.debt_id=? ORDER BY x.spent_on, x.id', [$debt['id']]),
        ]);
    }

    public function update(Request $request, Response $response, array $args): Response
    {
        $debt = $this->debt($request, $args['id']);
        return $this->attempt($request, $response, "/debts/{$debt['id']}", function (Input $in) use ($debt): string {
            $fields = $this->fields($in, true);
            // Under lock, like a payment: the total cannot drop below what was already paid
            $paid = $this->budget->lockDebt((int) $debt['id'])['paid'] ?? 0.0;
            if ((float) $fields['total_amount'] < $paid) {
                throw new ValidationError($this->t('debts.below_paid', ['paid' => $this->money->format($paid)]));
            }
            $this->db->update('debts', (int) $debt['id'], $fields + ['note' => $in->text('note', $this->t('fields.note'), 255, false)]);
            // Its payments move with it, so the spending stays where the debt is budgeted
            if ((int) $fields['category_id'] !== (int) $debt['category_id']) {
                $this->db->run('UPDATE expenses SET category_id=? WHERE debt_id=?', [$fields['category_id'], $debt['id']]);
            }
            $this->notice('good', 'debts.updated');
            return "/debts/{$debt['id']}";
        });
    }

    /** Records a payment as an expense of the debt's category, in the month it pays: the one chosen, or else the month of its date. */
    public function pay(Request $request, Response $response, array $args): Response
    {
        $debt = $this->debt($request, $args['id']);
        return $this->attempt($request, $response, "/debts/{$debt['id']}", function (Input $in) use ($request, $debt): string {
            $spentOn = $in->date('spent_on', $this->t('fields.date'));
            $amount = $in->amount('payment', $this->t('fields.amount'));
            // Read again under lock: a double submit must not fit twice in the same balance
            $balance = $this->budget->lockDebt((int) $debt['id'])['balance'] ?? 0.0;
            if ((float) $amount > $balance) {
                throw new ValidationError($this->t('debts.over_balance', ['balance' => $this->money->format($balance)]));
            }
            // Counts in the month it pays, as a bill payment does, even if it is paid some days before or after
            $ym = $in->raw('counts_in') === '' ? substr($spentOn, 0, 7) : $in->month('counts_in', $this->t('debts.counts_in'));
            $this->db->insert('expenses', [
                'month_id' => $this->openMonth($request, $ym),
                'spent_on' => $spentOn,
                'description' => $in->text('description', $this->t('fields.description'), 150),
                'category_id' => $debt['category_id'],
                'person_id' => $in->id('person_id', $this->t('fields.person')),
                'amount' => $amount,
                'card_id' => $in->id('card_id', $this->t('fields.card'), false),
                'merchant' => $debt['supplier'],
                'debt_id' => $debt['id'],
                'created_by' => $request->getAttribute('user')['id'],
            ]);
            $this->notice('good', 'debts.paid_notice', ['concept' => $debt['concept'], 'month' => $this->translator->month($ym)]);
            return "/debts/{$debt['id']}";
        });
    }

    /** The payments stay as expenses: that money was spent. */
    public function delete(Request $request, Response $response, array $args): Response
    {
        $debt = $this->debt($request, $args['id']);
        $this->audit($request, 'debt_deleted', "{$debt['concept']} · {$debt['total_amount']}");
        $this->db->run('DELETE FROM debts WHERE id=?', [$debt['id']]);
        $this->notice('good', 'debts.deleted', ['concept' => $debt['concept']]);
        return $this->redirect($response, '/months/' . Month::current() . '/installments#debts');
    }
}
