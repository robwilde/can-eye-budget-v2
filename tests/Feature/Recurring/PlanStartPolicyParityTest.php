<?php

/** @noinspection StaticClosureCanBeUsedInspection */

declare(strict_types=1);

use App\Enums\PlanRefusal;
use App\Enums\PlanStartPolicy;
use App\Enums\RecurrenceFrequency;
use App\Enums\SuggestionStatus;
use App\Enums\SuggestionType;
use App\Enums\TransactionDirection;
use App\Exceptions\PlanWriteRefusedException;
use App\Livewire\AnalysisSuggestions;
use App\Livewire\PlanDeclarationForm;
use App\Livewire\RecurringTransactionReview;
use App\Models\Account;
use App\Models\AnalysisSuggestion;
use App\Models\Category;
use App\Models\PlannedTransaction;
use App\Models\User;
use App\Services\Recurring\PlanWriter;
use App\Services\SuggestionApplier;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Bus;
use Livewire\Livewire;
use Tests\Concerns\CallsApi;

uses(CallsApi::class);

beforeEach(function (): void {
    Bus::fake();
    useAppTimezone('UTC');
    $this->travelTo(CarbonImmutable::parse('2026-10-15 12:00:00', 'UTC'));
    $this->user = User::factory()->create();
    $this->account = Account::factory()->for($this->user)->create();
    $this->user->update(['primary_account_id' => $this->account->id]);
    $this->token = $this->apiTokenFor($this->user);
});

function startPolicyDeclare(object $test, string $description, string $amount, string $start): mixed
{
    return Livewire::actingAs($test->user)->test(PlanDeclarationForm::class)->call('open', 'bill')
        ->set('description', $description)->set('amount', $amount)->set('startDate', $start)->call('save');
}

function startPolicyApiPayload(object $test, array $overrides = []): array
{
    return $overrides + [
        'account_id' => $test->account->id,
        'amount' => 1599,
        'direction' => 'debit',
        'description' => 'Netflix',
        'start_date' => '2026-10-20',
        'frequency' => 'every-month',
    ];
}

function startPolicySuggestion(object $test, array $payload = []): AnalysisSuggestion
{
    return AnalysisSuggestion::factory()->create([
        'user_id' => $test->user->id,
        'type' => SuggestionType::RecurringTransaction,
        'payload' => $payload + [
            'account_id' => $test->account->id,
            'amount' => 1599,
            'direction' => TransactionDirection::Debit->value,
            'clean_description' => 'Netflix',
            'start_date' => '2026-07-20',
            'frequency' => RecurrenceFrequency::EveryMonth->value,
            'matched_transaction_ids' => [],
            'description' => 'NETFLIX',
            'category_id' => null,
            'confidence_score' => 0.9,
        ],
    ]);
}

it('accepts a first due date of today from the declaration form and refuses yesterday', function () {
    startPolicyDeclare($this, 'Rent', '100', '2026-10-15')->assertHasNoErrors();

    startPolicyDeclare($this, 'Water', '30', '2026-10-14')
        ->assertHasErrors('startDate')
        ->assertSee('The first due date cannot be in the past.');

    expect(PlannedTransaction::query()->pluck('description')->all())->toBe(['Rent']);
});

it('refuses a start of today from the API while the declaration form accepts it', function () {
    $this->apiCall('POST', 'planned-transactions', $this->token, startPolicyApiPayload($this, ['start_date' => '2026-10-15']))
        ->assertUnprocessable()->assertJsonValidationErrors('start_date');

    startPolicyDeclare($this, 'Netflix', '15.99', '2026-10-15')->assertHasNoErrors();

    expect(PlannedTransaction::query()->count())->toBe(1);
});

it('applies the same duplicate, account, category and recurring rules from the declaration form and the API', function (string $case, int $status, string $field) {
    $hidden = Category::factory()->for($this->user)->create(['is_hidden' => true]);
    $untracked = Account::factory()->for($this->user)->create(['is_tracked' => false]);
    PlannedTransaction::factory()->for($this->user)->for($this->account)->create([
        'description' => 'Netflix', 'amount' => 1599, 'direction' => TransactionDirection::Debit, 'merchant_key' => null, 'start_date' => '2026-11-01',
    ]);

    $form = Livewire::actingAs($this->user)->test(PlanDeclarationForm::class)->call('open', 'bill')
        ->set('description', 'Netflix')->set('amount', '15.99')->set('startDate', '2026-10-20');
    $overrides = [];

    if ($case === 'untracked account') {
        $form->set('accountId', $untracked->id);
        $overrides = ['account_id' => $untracked->id];
    }

    if ($case === 'hidden category') {
        $form->set('categoryId', $hidden->id);
        $overrides = ['category_id' => $hidden->id];
    }

    if ($case === 'recurring off') {
        $this->user->updatePreferences(['recurringEnabled' => false]);
    }

    $form->call('save');
    $api = $this->apiCall('POST', 'planned-transactions', $this->token, startPolicyApiPayload($this, $overrides));

    $api->assertStatus($status);

    if ($case === 'recurring off') {
        $form->assertSet('showModal', false);
    } else {
        $form->assertHasErrors($field);
    }

    expect(PlannedTransaction::query()->count())->toBe(1);
})->with([
    'duplicate' => ['duplicate', 409, 'description'],
    'untracked account' => ['untracked account', 422, 'accountId'],
    'hidden category' => ['hidden category', 422, 'categoryId'],
    'recurring off' => ['recurring off', 404, 'showModal'],
]);

it('keeps the past start date of a series found in the history', function () {
    $plan = app(SuggestionApplier::class)->applyRecurringTransaction(startPolicySuggestion($this), $this->user, null);

    expect($plan->start_date->toDateString())->toBe('2026-07-20');
});

it('lets the writer keep a past start only for the anchored policy', function () {
    $attributes = [
        'account_id' => $this->account->id, 'amount' => 500, 'direction' => TransactionDirection::Debit, 'description' => 'Old',
        'start_date' => '2026-01-05', 'frequency' => RecurrenceFrequency::EveryMonth,
    ];

    foreach ([[PlanStartPolicy::AfterToday, PlanRefusal::StartNotAfterToday], [PlanStartPolicy::TodayOrLater, PlanRefusal::StartInPast]] as [$policy, $refusal]) {
        try {
            app(PlanWriter::class)->create($this->user, $attributes, null, $policy);
            $thrown = null;
        } catch (PlanWriteRefusedException $exception) {
            $thrown = $exception->reason;
        }

        expect($thrown)->toBe($refusal);
    }

    expect(app(PlanWriter::class)->create($this->user, $attributes, null, PlanStartPolicy::Anchored)->start_date->toDateString())->toBe('2026-01-05');
});

it('refuses to accept a detected series the same way as a declared one', function (string $case, PlanRefusal $reason, int $status) {
    $account = $this->account;

    if ($case === 'untracked account') {
        $account = Account::factory()->for($this->user)->create(['is_tracked' => false]);
    }

    if ($case === 'duplicate') {
        PlannedTransaction::factory()->for($this->user)->for($this->account)->create([
            'description' => 'Netflix', 'amount' => 1599, 'direction' => TransactionDirection::Debit, 'merchant_key' => null, 'start_date' => '2026-11-01',
        ]);
    }

    $suggestion = startPolicySuggestion($this, ['account_id' => $account->id]);

    try {
        app(SuggestionApplier::class)->applyRecurringTransaction($suggestion, $this->user, null);
        $thrown = null;
    } catch (PlanWriteRefusedException $exception) {
        $thrown = $exception->reason;
    }

    $this->apiCall('POST', 'planned-transactions', $this->token, startPolicyApiPayload($this, ['account_id' => $account->id]))->assertStatus($status);

    expect($thrown)->toBe($reason)
        ->and($suggestion->fresh()->status)->toBe(SuggestionStatus::Pending)
        ->and(PlannedTransaction::query()->count())->toBe($case === 'duplicate' ? 1 : 0);
})->with([
    'untracked account' => ['untracked account', PlanRefusal::UntrackedAccount, 422],
    'duplicate' => ['duplicate', PlanRefusal::Duplicate, 409],
]);

it('refuses to accept a recurring suggestion from the providers page and the review while recurring is off', function () {
    $this->user->updatePreferences(['recurringEnabled' => false]);
    $first = startPolicySuggestion($this);
    $second = startPolicySuggestion($this, ['clean_description' => 'Spotify']);

    Livewire::actingAs($this->user)->test(AnalysisSuggestions::class)->call('acceptRecurringTransaction', $first->id);
    Livewire::actingAs($this->user)->test(RecurringTransactionReview::class)->call('accept', $second->id);

    expect(PlannedTransaction::query()->count())->toBe(0)
        ->and($first->fresh()->status)->toBe(SuggestionStatus::Pending)
        ->and($second->fresh()->status)->toBe(SuggestionStatus::Pending);
});
