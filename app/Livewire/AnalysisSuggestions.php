<?php

declare(strict_types=1);

namespace App\Livewire;

use App\Enums\PayFrequency;
use App\Enums\SuggestionStatus;
use App\Enums\SuggestionType;
use App\Exceptions\PlanWriteRefusedException;
use App\Livewire\Concerns\RecordsHandPickedCategories;
use App\Models\AnalysisSuggestion;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Recurring\PlanHistoryBackfiller;
use App\Services\RuleActionExecutor;
use App\Services\SuggestionApplier;
use Flux\Flux;
use Illuminate\Contracts\View\View;
use Livewire\Component;
use Throwable;

final class AnalysisSuggestions extends Component
{
    use RecordsHandPickedCategories;

    public string $payAmount = '';

    public string $payFrequency = '';

    public string $nextPayDate = '';

    public bool $payCycleFieldsLoaded = false;

    /** @var array<int, int|string|null> */
    public array $recurringCategories = [];

    public function updatedRecurringCategories(mixed $value, string $key): void
    {
        $this->markHandPicked($key);
    }

    public function acceptPrimaryAccount(int $suggestionId, SuggestionApplier $applier): void
    {
        $suggestion = $this->findPendingSuggestion($suggestionId, SuggestionType::PrimaryAccount);

        if (! $suggestion) {
            return;
        }

        /** @var User $user */
        $user = auth()->user();

        if (! $applier->applyPrimaryAccount($suggestion, $user)) {
            Flux::toast(text: 'That account cannot be your primary account', variant: 'danger');

            return;
        }

        Flux::toast(text: 'Primary account set', variant: 'success');
    }

    public function acceptPayCycle(int $suggestionId, SuggestionApplier $applier): void
    {
        $this->validate([
            'payAmount' => ['required', 'numeric', 'gt:0'],
            'payFrequency' => ['required', 'in:'.implode(',', array_column(PayFrequency::cases(), 'value'))],
            'nextPayDate' => ['required', 'date', 'after:today'],
        ]);

        $suggestion = $this->findPendingSuggestion($suggestionId, SuggestionType::PayCycle);

        if (! $suggestion) {
            return;
        }

        /** @var User $user */
        $user = auth()->user();

        $applier->applyPayCycle(
            $suggestion,
            $user,
            (int) round((float) $this->payAmount * 100),
            $this->payFrequency,
            $this->nextPayDate,
        );

        Flux::toast(text: 'Pay cycle configured', variant: 'success');
    }

    /**
     * @throws Throwable
     */
    public function acceptRecurringTransaction(int $suggestionId, SuggestionApplier $applier): void
    {
        $suggestion = $this->findPendingSuggestion($suggestionId, SuggestionType::RecurringTransaction);

        if (! $suggestion) {
            return;
        }

        $rawCategory = $this->recurringCategories[$suggestionId] ?? $suggestion->payload['category_id'] ?? null;
        $categoryId = $rawCategory !== '' && $rawCategory !== null ? (int) $rawCategory : null;

        if ($categoryId !== null && ! Category::visible()->where('user_id', auth()->id())->where('id', $categoryId)->exists()) {
            $categoryId = null;
        }

        /** @var User $user */
        $user = auth()->user();

        try {
            $plan = $applier->applyRecurringTransaction($suggestion, $user, $categoryId);
        } catch (PlanWriteRefusedException $exception) {
            Flux::toast(text: $exception->reason->suggestionMessage(), variant: 'warning');

            return;
        }

        app(PlanHistoryBackfiller::class)->run($plan, $user);
        $this->recordHandPicked($user, $suggestionId, $categoryId);

        Flux::toast(text: $categoryId !== null ? 'Recurring transaction created and all matching transactions categorised' : 'Recurring transaction created', variant: 'success');
    }

    public function copyRecurringTransaction(int $suggestionId): void
    {
        $suggestion = $this->findPendingSuggestion($suggestionId, SuggestionType::RecurringTransaction);

        if (! $suggestion) {
            return;
        }

        /** @var list<int> $matchedIds */
        $matchedIds = $suggestion->payload['matched_transaction_ids'] ?? [];

        $lastTransaction = Transaction::query()
            ->where('user_id', auth()->id())
            ->whereIn('id', $matchedIds)
            ->orderByDesc('post_date')
            ->orderByDesc('id')
            ->first();

        if ($lastTransaction === null) {
            return;
        }

        $this->dispatch('copy-transaction', id: $lastTransaction->id);
    }

    public function acceptUserRule(int $suggestionId, RuleActionExecutor $executor): void
    {
        $suggestion = $this->findPendingSuggestion($suggestionId, SuggestionType::UserRule);

        if (! $suggestion) {
            return;
        }

        $transaction = Transaction::findCurrentVersion(
            (int) $suggestion->payload['transaction_id'],
            (int) auth()->id(),
        );

        if (! $transaction) {
            return;
        }

        $executor->execute($transaction, $suggestion->payload['actions']);
        $this->resolveSuggestion($suggestion, SuggestionStatus::Accepted);

        Flux::toast(text: 'Rule applied to transaction', variant: 'success');
    }

    public function rejectSuggestion(int $suggestionId): void
    {
        $suggestion = AnalysisSuggestion::find($suggestionId);

        if (! $suggestion || $suggestion->user_id !== auth()->id()) {
            return;
        }

        if ($suggestion->status !== SuggestionStatus::Pending) {
            return;
        }

        $this->resolveSuggestion($suggestion, SuggestionStatus::Rejected);

        Flux::toast(text: 'Suggestion dismissed', variant: 'warning');
    }

    public function render(): View
    {
        $suggestions = AnalysisSuggestion::query()
            ->where('user_id', auth()->id())
            ->pending()
            ->where('type', '!=', SuggestionType::PlannedPaymentMatch)
            ->unless((bool) config('budget.recurring_detection'), fn ($q) => $q->where('type', '!=', SuggestionType::RecurringTransaction))
            ->get()
            ->groupBy(fn (AnalysisSuggestion $s) => $s->type->value);

        if (! $this->payCycleFieldsLoaded) {
            $payCycleSuggestions = $suggestions->get(SuggestionType::PayCycle->value);

            if ($payCycleSuggestions?->isNotEmpty()) {
                $payload = $payCycleSuggestions->first()->payload;
                $this->payAmount = number_format($payload['pay_amount'] / 100, 2, '.', '');
                $this->payFrequency = $payload['pay_frequency'];
                $this->nextPayDate = $payload['next_pay_date'];
                $this->payCycleFieldsLoaded = true;
            }
        }

        $recurringTransactions = $suggestions->get(SuggestionType::RecurringTransaction->value);

        if ($recurringTransactions) {
            foreach ($recurringTransactions as $suggestion) {
                if (! array_key_exists($suggestion->id, $this->recurringCategories)) {
                    $this->recurringCategories[$suggestion->id] = $suggestion->payload['category_id'] ?? null;
                }
            }
        }

        $ruleTransactionDescriptions = [];
        $userRuleSuggestions = $suggestions->get(SuggestionType::UserRule->value);

        if ($userRuleSuggestions?->isNotEmpty()) {
            $transactionIds = $userRuleSuggestions
                ->pluck('payload.transaction_id')
                ->filter()
                ->unique()
                ->values();

            $ruleTransactionDescriptions = Transaction::whereIn('id', $transactionIds)
                ->where('user_id', auth()->id())
                ->pluck('description', 'id')
                ->all();
        }

        return view('livewire.analysis-suggestions', [
            'suggestions' => $suggestions,
            'categories' => Category::visibleSortedByFullPath((int) auth()->id()),
            'ruleTransactionDescriptions' => $ruleTransactionDescriptions,
        ]);
    }

    private function findPendingSuggestion(int $suggestionId, SuggestionType $type): ?AnalysisSuggestion
    {
        $suggestion = AnalysisSuggestion::find($suggestionId);

        if (! $suggestion || $suggestion->user_id !== auth()->id()) {
            return null;
        }

        if ($suggestion->status !== SuggestionStatus::Pending) {
            return null;
        }

        if ($suggestion->type !== $type) {
            return null;
        }

        return $suggestion;
    }

    private function resolveSuggestion(AnalysisSuggestion $suggestion, SuggestionStatus $status): void
    {
        $suggestion->update([
            'status' => $status,
            'resolved_at' => now(),
        ]);
    }
}
