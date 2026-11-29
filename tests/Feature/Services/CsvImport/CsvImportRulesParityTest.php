<?php

/** @noinspection StaticClosureCanBeUsedInspection */

declare(strict_types=1);

use App\DTOs\CsvFormat;
use App\Enums\CsvMappingRefusal;
use App\Enums\CsvSignConvention;
use App\Jobs\ImportCsvTransactionsJob;
use App\Livewire\ImportBank;
use App\Models\Account;
use App\Models\User;
use App\Services\CsvImport\CsvColumnMapper;
use App\Services\CsvImport\CsvImportPreparer;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Concerns\CallsApi;

uses(CallsApi::class);

beforeEach(function (): void {
    Queue::fake();
    Storage::fake('local');
    $this->user = User::factory()->create();
    $this->account = Account::factory()->for($this->user)->csvImport()->create();
});

function csvRulesApiPost(string $token, int $accountId, string $content): Illuminate\Testing\TestResponse
{
    app('auth')->forgetGuards();

    return test()->withToken($token)->post('/api/v1/imports', [
        'file' => UploadedFile::fake()->createWithContent('statement.csv', $content),
        'account_id' => $accountId,
    ], ['Accept' => 'application/json']);
}

function csvRulesWebConfirm(object $test, string $content, array $mapping): mixed
{
    $component = Livewire::actingAs($test->user)->test(ImportBank::class)
        ->set('accountChoice', 'existing')
        ->set('accountId', $test->account->id)
        ->set('file', UploadedFile::fake()->createWithContent('statement.csv', $content))
        ->call('uploadAndDetectHeaders');

    foreach ($mapping as $field => $value) {
        $component->set('mapping.'.$field, $value);
    }

    return $component->call('confirmImport');
}

it('decides which column mappings can be imported in one place', function (array $mapping, ?CsvMappingRefusal $expected) {
    $base = [
        CsvColumnMapper::FIELD_DATE => 'Date',
        CsvColumnMapper::FIELD_AMOUNT => 'Amount',
        CsvColumnMapper::FIELD_DEBIT => null,
        CsvColumnMapper::FIELD_CREDIT => null,
    ];

    expect(app(CsvImportPreparer::class)->mappingRefusal([...$base, ...$mapping]))->toBe($expected);
})->with([
    'complete signed amount' => [[], null],
    'debit and credit columns' => [[CsvColumnMapper::FIELD_AMOUNT => null, CsvColumnMapper::FIELD_DEBIT => 'Out', CsvColumnMapper::FIELD_CREDIT => 'In'], null],
    'no date' => [[CsvColumnMapper::FIELD_DATE => ''], CsvMappingRefusal::NoDateColumn],
    'no amount' => [[CsvColumnMapper::FIELD_AMOUNT => null], CsvMappingRefusal::NoAmountColumn],
    'signed and split' => [[CsvColumnMapper::FIELD_DEBIT => 'Out'], CsvMappingRefusal::BothAmountColumns],
    'type column missing' => [[CsvFormat::KEY_SIGN => CsvSignConvention::TypeColumn->value], CsvMappingRefusal::NoTypeColumn],
]);

it('says a file has no rows when the rows to skip cover every line', function () {
    $preparer = app(CsvImportPreparer::class);
    $format = new CsvFormat(skipRows: 3);

    expect($preparer->skipLeavesNoRows($format, 3))->toBeTrue()
        ->and($preparer->skipLeavesNoRows($format, 4))->toBeFalse()
        ->and($preparer->skipLeavesNoRows(null, 1))->toBeFalse();
});

it('refuses the same unimportable mappings from the import screen and the API', function (string $content, string $webField, array $webMapping, string $apiMessage) {
    csvRulesWebConfirm($this, "Date,Description,Amount\n10/05/2026,Coffee,-4.50\n", $webMapping)->assertHasErrors([$webField]);

    csvRulesApiPost($this->apiTokenFor($this->user), $this->account->id, $content)->assertUnprocessable()->assertJsonValidationErrors(['file' => $apiMessage]);

    Queue::assertNotPushed(ImportCsvTransactionsJob::class);
})->with([
    'no date column' => ["Description,Amount\nCoffee,-4.50\n", 'mapping.date', [CsvColumnMapper::FIELD_DATE => ''], 'No date column could be found in that file.'],
    'no amount column' => ["Date,Description\n10/05/2026,Coffee\n", 'mapping.amount', [CsvColumnMapper::FIELD_AMOUNT => ''], 'No single amount column, or debit and credit columns, could be found in that file.'],
]);

it('refuses a mapping that cannot be imported from the import screen and the API', function (string $content, array $saved, array $screenSaved, array $screenEdit, string $screenField, string $apiMessage) {
    $base = [
        CsvColumnMapper::FIELD_DATE => 'Date',
        CsvColumnMapper::FIELD_AMOUNT => 'Amount',
        CsvFormat::KEY_DATE => 'd/m/Y',
    ];

    $this->account->update(['column_mapping' => [...$base, ...$saved]]);
    csvRulesApiPost($this->apiTokenFor($this->user), $this->account->id, $content)->assertUnprocessable()->assertJsonValidationErrors(['file' => $apiMessage]);

    $this->account->update(['column_mapping' => [...$base, ...$screenSaved]]);
    csvRulesWebConfirm($this, $content, $screenEdit)->assertHasErrors([$screenField]);

    Queue::assertNotPushed(ImportCsvTransactionsJob::class);
})->with([
    'signed and debit columns both mapped' => ["Date,Description,Amount,Debit\n10/05/2026,Coffee,-4.50,4.50\n", [], [], [], 'mapping.amount', 'No single amount column, or debit and credit columns, could be found in that file.'],
    'type column sign without a type column' => ["Date,Description,Amount\n10/05/2026,Coffee,-4.50\n", [CsvFormat::KEY_SIGN => CsvSignConvention::TypeColumn->value], [CsvFormat::KEY_SIGN => CsvSignConvention::TypeColumn->value], [], 'mapping.type', 'No transaction type column could be found in that file.'],
    'skip rows covering the whole file' => ["\n\nDate,Description,Amount\n10/05/2026,Coffee,-4.50\n", [CsvFormat::KEY_SKIP => 2], [CsvFormat::KEY_SKIP => 2], [], 'mapping.skip_rows', 'That file has no transactions to import.'],
]);
