<?php

/** @noinspection StaticClosureCanBeUsedInspection */

declare(strict_types=1);

use App\Enums\PlannedTransactionStatus;
use App\Enums\PlanOrigin;
use App\Enums\RecurrenceFrequency;
use App\Enums\TransactionDirection;
use App\Events\TransactionEntered;
use App\Events\TransactionReconciled;
use App\Livewire\TransactionModal;
use App\Models\Account;
use App\Models\PlannedTransaction;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Concerns\CallsApi;

uses(CallsApi::class);

beforeEach(function (): void {
    useAppTimezone('UTC');
    $this->travelTo('2026-10-15 12:00:00');
    $this->user = User::factory()->create();
    $this->account = Account::factory()->for($this->user)->create();
});

function sharedWriterPlan(User $user, Account $account, array $overrides = []): PlannedTransaction
{
    return PlannedTransaction::factory()->for($user)->for($account)->create($overrides + [
        'description' => 'Netflix',
        'amount' => 1599,
        'direction' => TransactionDirection::Debit,
        'frequency' => RecurrenceFrequency::EveryMonth,
        'start_date' => '2026-10-20',
        'merchant_key' => null,
        'category_id' => null,
        'status' => PlannedTransactionStatus::Active,
    ]);
}

function sharedWriterEnterPlan(object $test, PlannedTransaction $plan, string $date): mixed
{
    return Livewire::actingAs($test->user)->test(TransactionModal::class)
        ->dispatch('edit-planned-transaction', id: $plan->id)
        ->set('mode', 'enter')
        ->set('transactionType', 'expense')
        ->set('descriptionInput', '15.99 Netflix')
        ->set('accountId', $test->account->id)
        ->set('date', $date)
        ->call('save');
}

it('records a planned occurrence once when the same submission arrives twice', function () {
    $plan = sharedWriterPlan($this->user, $this->account, ['start_date' => '2026-10-01']);
    Str::createUuidsUsing(fn () => Str::of('00000000-0000-4000-8000-000000000001')->toString());

    $submit = fn () => Livewire::actingAs($this->user)->test(TransactionModal::class)
        ->dispatch('edit-planned-transaction', id: $plan->id, occurrenceDate: '2026-10-01')
        ->set('transactionType', 'expense')
        ->set('descriptionInput', '15.99 Netflix')
        ->set('accountId', $this->account->id)
        ->set('date', '2026-10-01')
        ->call('save')
        ->assertHasNoErrors();

    try {
        $submit();
        $submit();
    } finally {
        Str::createUuidsNormally();
    }

    $rows = Transaction::query()->where('user_id', $this->user->id)->get();

    expect($rows)->toHaveCount(1)
        ->and($rows->first()->planned_transaction_id)->toBe($plan->id)
        ->and($plan->fresh()->status)->toBe(PlannedTransactionStatus::Active);
});

it('records a planned occurrence without telling the ingest listeners', function () {
    Event::fake([TransactionEntered::class, TransactionReconciled::class]);
    $plan = sharedWriterPlan($this->user, $this->account, ['start_date' => '2026-10-01']);

    Livewire::actingAs($this->user)->test(TransactionModal::class)
        ->dispatch('edit-planned-transaction', id: $plan->id, occurrenceDate: '2026-10-01')
        ->set('transactionType', 'expense')
        ->set('descriptionInput', '15.99 Netflix')
        ->set('accountId', $this->account->id)
        ->set('date', '2026-10-01')
        ->call('save')
        ->assertHasNoErrors();

    Event::assertNotDispatched(TransactionEntered::class);
    Event::assertNotDispatched(TransactionReconciled::class);
});

it('does not reconcile a converted plan to the plan it replaces', function () {
    Event::fake([TransactionEntered::class, TransactionReconciled::class]);
    $plan = sharedWriterPlan($this->user, $this->account, ['origin' => PlanOrigin::Detected]);

    sharedWriterEnterPlan($this, $plan, '2026-10-20')->assertHasNoErrors();

    $row = Transaction::query()->where('user_id', $this->user->id)->sole();

    expect($row->planned_transaction_id)->toBeNull()
        ->and($plan->fresh()->status)->toBe(PlannedTransactionStatus::Ended);
    Event::assertNotDispatched(TransactionReconciled::class);
    Event::assertDispatched(TransactionEntered::class);
});

it('converts a plan the way a manual entry and the API record the same transaction', function () {
    Event::fake([TransactionEntered::class, TransactionReconciled::class]);
    $plan = sharedWriterPlan($this->user, $this->account);
    $other = sharedWriterPlan($this->user, $this->account);

    sharedWriterEnterPlan($this, $plan, '2026-10-20')->assertHasNoErrors();

    $converted = Transaction::query()->where('user_id', $this->user->id)->sole();

    $apiUser = User::factory()->create();
    $apiAccount = Account::factory()->for($apiUser)->create();
    $apiPlan = sharedWriterPlan($apiUser, $apiAccount);

    $this->apiCall('POST', 'transactions', $this->apiTokenFor($apiUser), [
        'account_id' => $apiAccount->id, 'amount' => 1599, 'direction' => 'debit', 'post_date' => '2026-10-20', 'description' => 'Netflix',
    ])->assertCreated();

    $viaApi = Transaction::query()->where('user_id', $apiUser->id)->sole();

    expect($converted->planned_transaction_id)->toBe($other->id)
        ->and($viaApi->planned_transaction_id)->toBe($apiPlan->id);
    Event::assertDispatchedTimes(TransactionReconciled::class, 2);
    Event::assertNotDispatched(TransactionEntered::class);
});

it('keeps the plan when converting it fails to create the transaction', function () {
    $plan = sharedWriterPlan($this->user, $this->account);

    Transaction::creating(function (): never {
        throw new RuntimeException('create failed');
    });

    expect(fn () => sharedWriterEnterPlan($this, $plan, '2026-10-20'))->toThrow(RuntimeException::class, 'create failed');

    expect($plan->fresh())->not->toBeNull()
        ->and($plan->fresh()->status)->toBe(PlannedTransactionStatus::Active)
        ->and(Transaction::query()->where('user_id', $this->user->id)->count())->toBe(0);
});
