<?php

/** @noinspection StaticClosureCanBeUsedInspection */

declare(strict_types=1);

use App\Enums\PayFrequency;
use App\Enums\PlannedTransactionStatus;
use App\Enums\RecurrenceFrequency;
use App\Enums\SuggestionStatus;
use App\Enums\TransactionDirection;
use App\Livewire\AnalysisSuggestions;
use App\Models\Account;
use App\Models\AnalysisSuggestion;
use App\Models\Category;
use App\Models\PipelineRun;
use App\Models\PlannedTransaction;
use App\Models\Transaction;
use App\Models\User;
use App\Models\UserRule;
use App\Models\UserRuleGroup;
use Livewire\Livewire;

beforeEach(function () {
    $this->user = User::factory()->create();
    $this->account = Account::factory()->for($this->user)->create();
    $this->pipelineRun = PipelineRun::factory()->for($this->user)->create();
    config(['budget.recurring_detection' => true]);
});

function primaryAccountPayload(int $accountId, string $accountName = 'Everyday Account'): array
{
    return [
        'account_id' => $accountId,
        'account_name' => $accountName,
        'income_amount' => 300000,
        'income_frequency' => 'fortnightly',
        'income_description' => 'EMPLOYER PTY LTD',
        'confidence_score' => 0.85,
        'matched_transaction_ids' => [],
        'outbound_transfer_count' => 3,
    ];
}

function payCyclePayload(int $accountId, ?string $nextPayDate = null): array
{
    return [
        'pay_amount' => 300000,
        'pay_frequency' => 'fortnightly',
        'next_pay_date' => $nextPayDate ?? now()->addWeeks(2)->format('Y-m-d'),
        'source_account_id' => $accountId,
        'source_description' => 'EMPLOYER PTY LTD',
        'detected_dates' => ['2026-03-01', '2026-03-15'],
    ];
}

function recurringPayload(int $accountId, array $overrides = []): array
{
    return array_merge([
        'description' => 'NETFLIX',
        'clean_description' => 'Netflix',
        'amount' => 1699,
        'direction' => 'debit',
        'frequency' => 'every-month',
        'account_id' => $accountId,
        'category_id' => null,
        'matched_transaction_ids' => [],
        'start_date' => '2026-01-15',
        'confidence_score' => 0.92,
    ], $overrides);
}

function userRulePayload(int $ruleId, string $ruleName, int $transactionId, array $actions = []): array
{
    return [
        'rule_id' => $ruleId,
        'rule_name' => $ruleName,
        'transaction_id' => $transactionId,
        'actions' => $actions ?: [['type' => 'set_category', 'value' => '1']],
    ];
}

function createSuggestion(object $testContext, string $type, array $payload, array $overrides = []): AnalysisSuggestion
{
    $factory = AnalysisSuggestion::factory();

    $factory = match ($type) {
        'primary' => $factory->primaryAccount(),
        'payCycle' => $factory->payCycle(),
        'recurring' => $factory->recurringTransaction(),
        'userRule' => $factory->userRule(),
    };

    return $factory->create(array_merge([
        'pipeline_run_id' => $testContext->pipelineRun->id,
        'user_id' => $testContext->user->id,
        'payload' => $payload,
    ], $overrides));
}

// ─── Rendering ────────────────────────────────────────────

test('renders empty when no pending suggestions', function () {
    Livewire::actingAs($this->user)
        ->test(AnalysisSuggestions::class)
        ->assertDontSee('Analysis Suggestions');
});

// ─── CIB visual tokens (Ticket #213) ─────────────────────

test('primary-account suggestion uses the rule-suggest CIB class', function () {
    createSuggestion($this, 'primary', primaryAccountPayload($this->account->id));

    Livewire::actingAs($this->user)
        ->test(AnalysisSuggestions::class)
        ->assertSeeHtml('class="rule-suggest')
        ->assertSee('Primary Account Detected');
});

test('pay-cycle suggestion uses the rule-suggest CIB class', function () {
    createSuggestion($this, 'payCycle', payCyclePayload($this->account->id));

    Livewire::actingAs($this->user)
        ->test(AnalysisSuggestions::class)
        ->assertSeeHtml('class="rule-suggest')
        ->assertSee('Pay Cycle Detected');
});

test('recurring-transaction list wraps in day-card with passive tx-row markup', function () {
    createSuggestion($this, 'recurring', recurringPayload($this->account->id, [
        'matched_transaction_ids' => [1, 2, 3],
    ]));

    $component = Livewire::actingAs($this->user)
        ->test(AnalysisSuggestions::class);

    $component
        ->assertSeeHtml('class="day-card')
        ->assertSeeHtml('class="tx-row')
        ->assertDontSeeHtml("\$dispatch('edit-transaction'");
});

test('user-rule list wraps in day-card with passive tx-row markup', function () {
    $group = UserRuleGroup::factory()->for($this->user)->create();
    $rule = UserRule::factory()->for($this->user)->for($group, 'group')->create([
        'name' => 'Categorise Netflix',
    ]);
    $transaction = Transaction::factory()->create([
        'user_id' => $this->user->id,
        'account_id' => $this->account->id,
        'description' => 'NETFLIX SUBSCRIPTION',
    ]);

    createSuggestion($this, 'userRule', userRulePayload(
        $rule->id,
        'Categorise Netflix',
        $transaction->id,
    ));

    $component = Livewire::actingAs($this->user)
        ->test(AnalysisSuggestions::class);

    $component
        ->assertSeeHtml('class="day-card')
        ->assertSeeHtml('class="tx-row')
        ->assertDontSeeHtml("\$dispatch('edit-transaction'");
});

// ─── Accept/Dismiss button visibility (Bug #222) ──────────

test('primary-account accept button uses yellow-pill markup, not flux primary', function () {
    $suggestion = createSuggestion($this, 'primary', primaryAccountPayload($this->account->id));

    $component = Livewire::actingAs($this->user)
        ->test(AnalysisSuggestions::class)
        ->assertSeeHtml('wire:click="acceptPrimaryAccount('.$suggestion->id.')"')
        ->assertSeeHtml('bg-cib-yellow-400')
        ->assertSeeHtml('border-2 border-cib-black')
        ->assertSeeHtml('shadow-pop-sm')
        ->assertSee('Accept');

    expect($component->html())->toMatch('/wire:click="acceptPrimaryAccount\(\d+\)"[^>]*?bg-cib-yellow-400/s');
});

test('pay-cycle accept button uses yellow-pill markup, not flux primary', function () {
    $suggestion = createSuggestion($this, 'payCycle', payCyclePayload($this->account->id));

    $component = Livewire::actingAs($this->user)
        ->test(AnalysisSuggestions::class)
        ->assertSeeHtml('wire:click="acceptPayCycle('.$suggestion->id.')"')
        ->assertSeeHtml('bg-cib-yellow-400')
        ->assertSee('Accept');

    expect($component->html())->toMatch('/wire:click="acceptPayCycle\(\d+\)"[^>]*?bg-cib-yellow-400/s');
});

test('recurring-transaction accept button uses yellow-pill markup, not flux primary', function () {
    $suggestion = createSuggestion($this, 'recurring', recurringPayload($this->account->id, [
        'matched_transaction_ids' => [1, 2, 3],
    ]));

    $component = Livewire::actingAs($this->user)
        ->test(AnalysisSuggestions::class)
        ->assertSeeHtml('wire:click="acceptRecurringTransaction('.$suggestion->id.')"')
        ->assertSeeHtml('bg-cib-yellow-400')
        ->assertSee('Accept');

    expect($component->html())->toMatch('/wire:click="acceptRecurringTransaction\(\d+\)"[^>]*?bg-cib-yellow-400/s');
});
test('recurring-transaction suggestions are hidden when auto-detection is disabled', function () {
    config(['budget.recurring_detection' => false]);

    $suggestion = createSuggestion($this, 'recurring', recurringPayload($this->account->id));

    Livewire::actingAs($this->user)
        ->test(AnalysisSuggestions::class)
        ->assertDontSeeHtml('wire:click="acceptRecurringTransaction('.$suggestion->id.')"');
});

test('user-rule accept button uses yellow-pill markup, not flux primary', function () {
    $group = UserRuleGroup::factory()->for($this->user)->create();
    $rule = UserRule::factory()->for($this->user)->for($group, 'group')->create([
        'name' => 'Categorise Netflix',
    ]);
    $transaction = Transaction::factory()->create([
        'user_id' => $this->user->id,
        'account_id' => $this->account->id,
        'description' => 'NETFLIX SUBSCRIPTION',
    ]);

    $suggestion = createSuggestion($this, 'userRule', userRulePayload(
        $rule->id,
        'Categorise Netflix',
        $transaction->id,
    ));

    $component = Livewire::actingAs($this->user)
        ->test(AnalysisSuggestions::class)
        ->assertSeeHtml('wire:click="acceptUserRule('.$suggestion->id.')"')
        ->assertSeeHtml('bg-cib-yellow-400')
        ->assertSee('Accept');

    expect($component->html())->toMatch('/wire:click="acceptUserRule\(\d+\)"[^>]*?bg-cib-yellow-400/s');
});

test('dismiss button uses white-pill markup, not flux ghost', function () {
    $suggestion = createSuggestion($this, 'primary', primaryAccountPayload($this->account->id));

    $component = Livewire::actingAs($this->user)
        ->test(AnalysisSuggestions::class)
        ->assertSeeHtml('wire:click="rejectSuggestion('.$suggestion->id.')"')
        ->assertSeeHtml('bg-cib-white')
        ->assertSee('Dismiss');

    expect($component->html())->toMatch('/wire:click="rejectSuggestion\(\d+\)"[^>]*?bg-cib-white/s');
});

test('no flux:button markup remains in suggestion action clusters', function () {
    createSuggestion($this, 'primary', primaryAccountPayload($this->account->id));
    createSuggestion($this, 'payCycle', payCyclePayload($this->account->id));
    createSuggestion($this, 'recurring', recurringPayload($this->account->id, [
        'matched_transaction_ids' => [1, 2, 3],
    ]));

    Livewire::actingAs($this->user)
        ->test(AnalysisSuggestions::class)
        ->assertDontSeeHtml('data-flux-button');
});

test('displays primary account suggestion with account name', function () {
    createSuggestion($this, 'primary', primaryAccountPayload($this->account->id));

    Livewire::actingAs($this->user)
        ->test(AnalysisSuggestions::class)
        ->assertSee('Primary Account Detected')
        ->assertSee('Everyday Account')
        ->assertSee('$3,000.00')
        ->assertSee('Fortnightly');
});

test('displays pay cycle suggestion with pre-populated editable fields', function () {
    $nextPayDate = now()->addWeeks(2)->format('Y-m-d');

    createSuggestion($this, 'payCycle', payCyclePayload($this->account->id, $nextPayDate));

    Livewire::actingAs($this->user)
        ->test(AnalysisSuggestions::class)
        ->assertSee('Pay Cycle Detected')
        ->assertSet('payAmount', '3000.00')
        ->assertSet('payFrequency', 'fortnightly')
        ->assertSet('nextPayDate', $nextPayDate);
});

test('displays recurring transaction suggestions with details', function () {
    createSuggestion($this, 'recurring', recurringPayload($this->account->id, [
        'matched_transaction_ids' => [1, 2, 3],
    ]));

    Livewire::actingAs($this->user)
        ->test(AnalysisSuggestions::class)
        ->assertSee('Recurring Transactions Detected')
        ->assertSee('Netflix')
        ->assertSee('$16.99')
        ->assertSee('Every month')
        ->assertSee('3 matches');
});

test('does not display already resolved suggestions', function () {
    createSuggestion($this, 'primary', primaryAccountPayload($this->account->id, 'Resolved Account'), [
        'status' => SuggestionStatus::Accepted,
        'resolved_at' => now(),
    ]);

    createSuggestion($this, 'payCycle', payCyclePayload($this->account->id), [
        'status' => SuggestionStatus::Rejected,
        'resolved_at' => now(),
    ]);

    Livewire::actingAs($this->user)
        ->test(AnalysisSuggestions::class)
        ->assertDontSee('Analysis Suggestions')
        ->assertDontSee('Resolved Account');
});

// ─── Accept Primary Account ──────────────────────────────

test('accept primary account sets user primary_account_id and marks accepted', function () {
    $suggestion = createSuggestion($this, 'primary', primaryAccountPayload($this->account->id));

    Livewire::actingAs($this->user)
        ->test(AnalysisSuggestions::class)
        ->call('acceptPrimaryAccount', $suggestion->id);

    expect($this->user->fresh()->primary_account_id)->toBe($this->account->id)
        ->and($suggestion->fresh()->status)->toBe(SuggestionStatus::Accepted)
        ->and($suggestion->fresh()->resolved_at)->not->toBeNull();
});

test('cannot accept primary account suggestion belonging to another user', function () {
    $otherUser = User::factory()->create();
    $otherAccount = Account::factory()->for($otherUser)->create();
    $otherPipelineRun = PipelineRun::factory()->for($otherUser)->create();

    $suggestion = AnalysisSuggestion::factory()
        ->primaryAccount()
        ->create([
            'pipeline_run_id' => $otherPipelineRun->id,
            'user_id' => $otherUser->id,
            'payload' => primaryAccountPayload($otherAccount->id, 'Other Account'),
        ]);

    Livewire::actingAs($this->user)
        ->test(AnalysisSuggestions::class)
        ->call('acceptPrimaryAccount', $suggestion->id);

    expect($this->user->fresh()->primary_account_id)->toBeNull()
        ->and($suggestion->fresh()->status)->toBe(SuggestionStatus::Pending);
});

// ─── Accept Pay Cycle ────────────────────────────────────

test('accept pay cycle updates user pay fields and marks accepted', function () {
    $nextPayDate = now()->addWeeks(2)->format('Y-m-d');

    $suggestion = createSuggestion($this, 'payCycle', payCyclePayload($this->account->id, $nextPayDate));

    Livewire::actingAs($this->user)
        ->test(AnalysisSuggestions::class)
        ->call('acceptPayCycle', $suggestion->id);

    $user = $this->user->fresh();

    expect($user->pay_amount)->toBe(300000)
        ->and($user->pay_frequency)->toBe(PayFrequency::Fortnightly)
        ->and($user->next_pay_date->format('Y-m-d'))->toBe($nextPayDate)
        ->and($suggestion->fresh()->status)->toBe(SuggestionStatus::Accepted);
});

test('accept pay cycle uses edited form values when user modifies fields', function () {
    $originalDate = now()->addWeeks(2)->format('Y-m-d');
    $editedDate = now()->addWeeks(3)->format('Y-m-d');

    $suggestion = createSuggestion($this, 'payCycle', payCyclePayload($this->account->id, $originalDate));

    Livewire::actingAs($this->user)
        ->test(AnalysisSuggestions::class)
        ->set('payAmount', '3500.00')
        ->set('payFrequency', 'weekly')
        ->set('nextPayDate', $editedDate)
        ->call('acceptPayCycle', $suggestion->id);

    $user = $this->user->fresh();

    expect($user->pay_amount)->toBe(350000)
        ->and($user->pay_frequency)->toBe(PayFrequency::Weekly)
        ->and($user->next_pay_date->format('Y-m-d'))->toBe($editedDate);
});

test('accept pay cycle creates the recurring income planned transaction when a primary account is set', function () {
    $this->user->update(['primary_account_id' => $this->account->id]);
    $nextPayDate = now()->addWeeks(2)->format('Y-m-d');

    $suggestion = createSuggestion($this, 'payCycle', payCyclePayload($this->account->id, $nextPayDate));

    Livewire::actingAs($this->user)
        ->test(AnalysisSuggestions::class)
        ->call('acceptPayCycle', $suggestion->id);

    $income = PlannedTransaction::query()
        ->where('user_id', $this->user->id)
        ->where('is_pay_cycle_income', true)
        ->get();

    expect($income)->toHaveCount(1)
        ->and($income->first()->direction)->toBe(TransactionDirection::Credit)
        ->and($income->first()->amount)->toBe(300000)
        ->and($income->first()->frequency)->toBe(RecurrenceFrequency::Every2Weeks)
        ->and($income->first()->start_date->format('Y-m-d'))->toBe($nextPayDate)
        ->and($income->first()->account_id)->toBe($this->account->id)
        ->and($income->first()->description)->toBe('EMPLOYER PTY LTD')
        ->and($suggestion->fresh()->status)->toBe(SuggestionStatus::Accepted);
});

test('accept pay cycle validates required fields and rejects invalid input', function () {
    $suggestion = createSuggestion($this, 'payCycle', payCyclePayload($this->account->id));

    Livewire::actingAs($this->user)
        ->test(AnalysisSuggestions::class)
        ->set('payAmount', '')
        ->set('payFrequency', '')
        ->set('nextPayDate', '')
        ->call('acceptPayCycle', $suggestion->id)
        ->assertHasErrors(['payAmount', 'payFrequency', 'nextPayDate']);

    expect($suggestion->fresh()->status)->toBe(SuggestionStatus::Pending);
});

// ─── Accept Recurring Transaction ────────────────────────

test('accept recurring transaction creates planned transaction with correct attributes', function () {
    $category = Category::factory()->for($this->user)->create();

    $suggestion = createSuggestion($this, 'recurring', recurringPayload($this->account->id, [
        'category_id' => $category->id,
    ]));

    Livewire::actingAs($this->user)
        ->test(AnalysisSuggestions::class)
        ->call('acceptRecurringTransaction', $suggestion->id);

    $planned = PlannedTransaction::where('user_id', $this->user->id)->first();

    expect($planned)->not->toBeNull()
        ->and($planned->account_id)->toBe($this->account->id)
        ->and($planned->amount)->toBe(1699)
        ->and($planned->direction)->toBe(TransactionDirection::Debit)
        ->and($planned->description)->toBe('Netflix')
        ->and($planned->frequency)->toBe(RecurrenceFrequency::EveryMonth)
        ->and($planned->status)->toBe(PlannedTransactionStatus::Active)
        ->and($planned->category_id)->toBe($category->id)
        ->and($suggestion->fresh()->status)->toBe(SuggestionStatus::Accepted);
});

test('accept recurring transaction links matched transactions via planned_transaction_id', function () {
    $tx1 = Transaction::factory()->create(['user_id' => $this->user->id, 'account_id' => $this->account->id]);
    $tx2 = Transaction::factory()->create(['user_id' => $this->user->id, 'account_id' => $this->account->id]);

    $suggestion = createSuggestion($this, 'recurring', recurringPayload($this->account->id, [
        'clean_description' => 'Spotify',
        'amount' => 1299,
        'matched_transaction_ids' => [$tx1->id, $tx2->id],
    ]));

    Livewire::actingAs($this->user)
        ->test(AnalysisSuggestions::class)
        ->call('acceptRecurringTransaction', $suggestion->id);

    $planned = PlannedTransaction::where('user_id', $this->user->id)->first();

    expect($tx1->fresh()->planned_transaction_id)->toBe($planned->id)
        ->and($tx2->fresh()->planned_transaction_id)->toBe($planned->id);
});

test('accept recurring transaction applies selected category to planned and linked transactions', function () {
    $category = Category::factory()->for($this->user)->create();
    $tx1 = Transaction::factory()->create([
        'user_id' => $this->user->id,
        'account_id' => $this->account->id,
        'category_id' => null,
    ]);

    $suggestion = createSuggestion($this, 'recurring', recurringPayload($this->account->id, [
        'clean_description' => 'Gym Membership',
        'amount' => 5000,
        'frequency' => 'every-2-weeks',
        'category_id' => null,
        'matched_transaction_ids' => [$tx1->id],
    ]));

    Livewire::actingAs($this->user)
        ->test(AnalysisSuggestions::class)
        ->set("recurringCategories.{$suggestion->id}", (string) $category->id)
        ->call('acceptRecurringTransaction', $suggestion->id);

    $planned = PlannedTransaction::where('user_id', $this->user->id)->first();

    expect($planned->category_id)->toBe($category->id)
        ->and($tx1->fresh()->category_id)->toBe($category->id);
});

test('accept recurring transaction falls back to null for hidden category', function () {
    $hiddenCategory = Category::factory()->for($this->user)->hidden()->create();

    $suggestion = createSuggestion($this, 'recurring', recurringPayload($this->account->id));

    Livewire::actingAs($this->user)
        ->test(AnalysisSuggestions::class)
        ->set("recurringCategories.{$suggestion->id}", (string) $hiddenCategory->id)
        ->call('acceptRecurringTransaction', $suggestion->id);

    $planned = PlannedTransaction::where('user_id', $this->user->id)->first();

    expect($planned)->not->toBeNull()
        ->and($planned->category_id)->toBeNull();
});

// ─── Reject ──────────────────────────────────────────────

test('reject marks suggestion as rejected with resolved_at', function () {
    $suggestion = createSuggestion($this, 'primary', primaryAccountPayload($this->account->id));

    Livewire::actingAs($this->user)
        ->test(AnalysisSuggestions::class)
        ->call('rejectSuggestion', $suggestion->id);

    expect($suggestion->fresh()->status)->toBe(SuggestionStatus::Rejected)
        ->and($suggestion->fresh()->resolved_at)->not->toBeNull();
});

test('cannot reject already resolved suggestion', function () {
    $suggestion = createSuggestion($this, 'primary', primaryAccountPayload($this->account->id), [
        'status' => SuggestionStatus::Accepted,
        'resolved_at' => now(),
    ]);

    Livewire::actingAs($this->user)
        ->test(AnalysisSuggestions::class)
        ->call('rejectSuggestion', $suggestion->id);

    expect($suggestion->fresh()->status)->toBe(SuggestionStatus::Accepted);
});

// ─── Accept User Rule ───────────────────────────────────

test('displays user rule suggestion with rule name and actions summary', function () {
    $group = UserRuleGroup::factory()->for($this->user)->create();
    $rule = UserRule::factory()->for($this->user)->for($group, 'group')->create([
        'name' => 'Categorise Netflix',
    ]);
    $transaction = Transaction::factory()->create([
        'user_id' => $this->user->id,
        'account_id' => $this->account->id,
        'description' => 'NETFLIX SUBSCRIPTION',
    ]);

    createSuggestion($this, 'userRule', userRulePayload(
        $rule->id,
        'Categorise Netflix',
        $transaction->id,
        [['type' => 'set_category', 'value' => '1']],
    ));

    Livewire::actingAs($this->user)
        ->test(AnalysisSuggestions::class)
        ->assertSee('Rule Matches')
        ->assertSee('Categorise Netflix')
        ->assertSee('Set Category');
});

test('accept user rule executes actions on transaction and marks accepted', function () {
    $category = Category::factory()->for($this->user)->create();
    $group = UserRuleGroup::factory()->for($this->user)->create();
    $rule = UserRule::factory()->for($this->user)->for($group, 'group')->create([
        'name' => 'Auto-categorise',
    ]);
    $transaction = Transaction::factory()->create([
        'user_id' => $this->user->id,
        'account_id' => $this->account->id,
        'category_id' => null,
    ]);

    $suggestion = createSuggestion($this, 'userRule', userRulePayload(
        $rule->id,
        'Auto-categorise',
        $transaction->id,
        [['type' => 'set_category', 'value' => (string) $category->id]],
    ));

    Livewire::actingAs($this->user)
        ->test(AnalysisSuggestions::class)
        ->call('acceptUserRule', $suggestion->id);

    expect($transaction->fresh()->category_id)->toBe($category->id)
        ->and($suggestion->fresh()->status)->toBe(SuggestionStatus::Accepted)
        ->and($suggestion->fresh()->resolved_at)->not->toBeNull();
});

test('reject user rule marks suggestion as rejected', function () {
    $group = UserRuleGroup::factory()->for($this->user)->create();
    $rule = UserRule::factory()->for($this->user)->for($group, 'group')->create();
    $transaction = Transaction::factory()->create([
        'user_id' => $this->user->id,
        'account_id' => $this->account->id,
    ]);

    $suggestion = createSuggestion($this, 'userRule', userRulePayload(
        $rule->id,
        $rule->name,
        $transaction->id,
    ));

    Livewire::actingAs($this->user)
        ->test(AnalysisSuggestions::class)
        ->call('rejectSuggestion', $suggestion->id);

    expect($suggestion->fresh()->status)->toBe(SuggestionStatus::Rejected)
        ->and($suggestion->fresh()->resolved_at)->not->toBeNull();
});

// ─── Edge Cases ──────────────────────────────────────────

test('component hidden when all suggestions are resolved', function () {
    createSuggestion($this, 'primary', primaryAccountPayload($this->account->id), [
        'status' => SuggestionStatus::Accepted,
        'resolved_at' => now(),
    ]);

    createSuggestion($this, 'payCycle', payCyclePayload($this->account->id), [
        'status' => SuggestionStatus::Rejected,
        'resolved_at' => now(),
    ]);

    Livewire::actingAs($this->user)
        ->test(AnalysisSuggestions::class)
        ->assertDontSee('Analysis Suggestions');
});

test('clicking a recurring suggestion dispatches copy-transaction for the most recent match', function () {
    $older = Transaction::factory()->create([
        'user_id' => $this->user->id,
        'account_id' => $this->account->id,
        'post_date' => '2026-03-15',
    ]);
    $newer = Transaction::factory()->create([
        'user_id' => $this->user->id,
        'account_id' => $this->account->id,
        'post_date' => '2026-04-15',
    ]);

    $suggestion = createSuggestion($this, 'recurring', recurringPayload($this->account->id, [
        'matched_transaction_ids' => [$older->id, $newer->id],
    ]));

    Livewire::actingAs($this->user)
        ->test(AnalysisSuggestions::class)
        ->call('copyRecurringTransaction', $suggestion->id)
        ->assertDispatched('copy-transaction', id: $newer->id);
});

test('recurring suggestion row is clickable to copy the last transaction', function () {
    $suggestion = createSuggestion($this, 'recurring', recurringPayload($this->account->id, [
        'matched_transaction_ids' => [1, 2, 3],
    ]));

    Livewire::actingAs($this->user)
        ->test(AnalysisSuggestions::class)
        ->assertSeeHtml('wire:click="copyRecurringTransaction('.$suggestion->id.')"');
});

test('accepting a recurring suggestion records a recent pick only for a hand-picked category', function () {
    $prefilled = Category::factory()->for($this->user)->create();
    $picked = Category::factory()->for($this->user)->create();
    $suggestion = createSuggestion($this, 'recurring', recurringPayload($this->account->id, ['category_id' => $prefilled->id]));

    Livewire::actingAs($this->user)->test(AnalysisSuggestions::class)->call('acceptRecurringTransaction', $suggestion->id);

    expect($this->user->fresh()->preferences->recentCategoryIds)->toBe([]);

    $second = createSuggestion($this, 'recurring', recurringPayload($this->account->id, ['category_id' => $prefilled->id, 'description' => 'SPOTIFY', 'clean_description' => 'Spotify']));

    Livewire::actingAs($this->user)
        ->test(AnalysisSuggestions::class)
        ->set('recurringCategories.'.$second->id, $picked->id)
        ->call('acceptRecurringTransaction', $second->id);

    expect($this->user->fresh()->preferences->recentCategoryIds)->toBe([$picked->id]);
});
