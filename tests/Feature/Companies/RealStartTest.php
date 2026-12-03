<?php

use App\Models\AccountingEntry;
use App\Models\CatalogItem;
use App\Models\Company;
use App\Models\CreditNote;
use App\Models\Expense;
use App\Models\FixedAsset;
use App\Models\Invoice;
use App\Models\Party;
use App\Models\Payment;
use App\Models\Quote;
use App\Models\TreasuryAccount;
use App\Models\TreasuryTransaction;
use App\Models\User;
use App\Modules\Administration\Database\Seeders\RolesAndPermissionsSeeder;
use App\Modules\Administration\Enums\Role;
use App\Modules\Catalog\Enums\ItemType;
use App\Modules\FixedAssets\Enums\AssetCategory;
use App\Modules\FixedAssets\Enums\AssetStatus;
use App\Modules\Invoices\Enums\InvoiceStatus;
use App\Modules\Parties\Enums\PartyType;
use App\Modules\Payments\Enums\PaymentMethod;
use App\Modules\Treasury\Enums\TreasuryAccountType;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('local');
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->company = Company::current();
    $this->admin = User::factory()->forCompany($this->company)->create();
    $this->admin->assignRole(Role::Administrateur->value);
    $this->actingAs($this->admin);

    // Trial activity entered through the real screens.
    $this->bank = TreasuryAccount::create(['name' => 'Banque essai', 'type' => TreasuryAccountType::Bank, 'currency' => 'USD', 'opening_balance' => 100, 'is_active' => true, 'created_by' => $this->admin->id]);
    $this->cash = TreasuryAccount::create(['name' => 'Caisse essai', 'type' => TreasuryAccountType::Cash, 'currency' => 'USD', 'opening_balance' => 0, 'is_active' => true, 'created_by' => $this->admin->id]);
    $party = Party::create(['type' => PartyType::Both, 'name' => 'Client essai', 'is_active' => true]);
    $invoice = Invoice::create(['party_id' => $party->id, 'status' => InvoiceStatus::Draft, 'issue_date' => today(), 'due_date' => today(), 'currency' => 'USD', 'subtotal' => 100, 'discount_total' => 0, 'tax_total' => 16, 'total' => 116, 'created_by' => $this->admin->id]);
    $invoice->lines()->create(['position' => 1, 'sku' => 'S', 'description' => 'Service', 'unit' => 'u', 'quantity' => 1, 'unit_price' => 100, 'discount_rate' => 0, 'tax_rate' => 16, 'subtotal' => 100, 'discount_amount' => 0, 'tax_amount' => 16, 'total' => 116]);
    $this->patch(route('invoices.validate', $invoice))->assertSessionHas('success');
    $this->post(route('payments.store', $invoice), ['payment_date' => today()->toDateString(), 'amount' => 50, 'method' => PaymentMethod::Cash->value, 'treasury_account_id' => $this->cash->id])->assertSessionHasNoErrors();
    $this->post(route('treasury.transactions.store'), ['treasury_account_id' => $this->bank->id, 'type' => 'outflow', 'transaction_date' => today()->toDateString(), 'amount' => 10, 'description' => 'Frais essai'])->assertSessionHasNoErrors();
    $this->post(route('expenses.store'), ['supplier_id' => $party->id, 'expense_date' => today()->toDateString(), 'due_date' => today()->toDateString(), 'description' => 'Achat essai', 'currency' => 'USD', 'subtotal' => 20, 'tax_total' => 0])->assertSessionHasNoErrors();
});

function realStartForm(array $overrides = []): array
{
    return array_replace_recursive([
        'start_date' => today()->toDateString(),
        'archive_confirmed' => '1',
        'company_name' => Company::current()->name,
        'password' => 'password',
        'accounts' => [
            test()->bank->id => ['keep' => '1', 'name' => 'Banque principale', 'type' => 'bank', 'currency' => 'USD', 'opening_balance' => '1500'],
            test()->cash->id => ['keep' => '0', 'name' => 'Caisse essai', 'type' => 'cash', 'currency' => 'USD', 'opening_balance' => ''],
        ],
    ], $overrides);
}

it('archives the trial data, clears it and keeps the real treasury accounts', function () {
    expect(Invoice::count())->toBe(1)->and(AccountingEntry::count())->toBeGreaterThan(0);

    $this->post(route('administration.data.real-start'), realStartForm())
        ->assertSessionHasNoErrors()
        ->assertSessionHas('success');

    $company = $this->company->refresh();
    expect($company->real_started_at)->not->toBeNull()
        ->and(Invoice::count())->toBe(0)
        ->and(AccountingEntry::count())->toBe(0)
        ->and(TreasuryAccount::pluck('name')->all())->toBe(['Banque principale'])
        ->and((float) TreasuryAccount::sole()->opening_balance)->toBe(1500.0);
    Storage::disk('local')->assertExists($company->real_start_archive_path);
});

it('clears every kind of trial record without being blocked by their links', function () {
    $party = Party::firstOrFail();
    // Quote converted into an invoice with an advance, then a credit note.
    $item = CatalogItem::create(['type' => ItemType::Service, 'sku' => 'SRV-ESSAI', 'name' => 'Prestation', 'unit' => 'jour', 'unit_price' => 100, 'currency' => 'USD', 'tax_rate' => 0, 'is_active' => true]);
    $this->post(route('quotes.store'), ['party_id' => $party->id, 'issue_date' => today()->toDateString(), 'valid_until' => today()->addMonth()->toDateString(), 'currency' => 'USD',
        'lines' => [['catalog_item_id' => $item->id, 'quantity' => 2, 'discount_rate' => 0]]])->assertSessionHasNoErrors();
    $quote = Quote::latest('id')->firstOrFail();
    $this->post(route('quotes.invoice', $quote))->assertRedirect();
    $invoice = Invoice::where('quote_id', $quote->id)->firstOrFail();
    $this->put(route('invoices.update', $invoice), ['issue_date' => today()->toDateString(), 'due_date' => today()->toDateString(), 'notes' => null,
        'deductions' => [['type' => 'advance', 'description' => 'Avance', 'quantity' => 1, 'unit_price' => 50, 'received_on' => today()->toDateString(), 'payment_method' => 'bank_transfer', 'treasury_account_id' => $this->bank->id]]])->assertSessionHasNoErrors();
    $this->patch(route('invoices.validate', $invoice))->assertSessionHas('success');
    $line = $invoice->lines()->firstOrFail();
    $this->post(route('credit-notes.store', $invoice), ['issue_date' => today()->toDateString(), 'reason' => 'Retour', 'lines' => [$line->id => 1]])->assertSessionHasNoErrors();
    // A reversed payment, a validated and paid expense, a transfer, a reconciliation.
    $this->patch(route('payments.reverse', Payment::oldest('id')->firstOrFail()), ['reversal_reason' => 'Erreur de saisie'])->assertSessionHasNoErrors();
    $expense = Expense::firstOrFail();
    $this->patch(route('expenses.validate', $expense))->assertSessionHasNoErrors();
    $this->post(route('expenses.pay', $expense), ['treasury_account_id' => $this->bank->id, 'payment_date' => today()->toDateString(), 'amount' => 20])->assertSessionHasNoErrors();
    $this->post(route('treasury.transactions.store'), ['treasury_account_id' => $this->bank->id, 'destination_account_id' => $this->cash->id, 'type' => 'transfer', 'transaction_date' => today()->toDateString(), 'amount' => 5, 'description' => 'Virement essai'])->assertSessionHasNoErrors();
    $this->post(route('treasury.reconciliations.store'), ['treasury_account_id' => $this->bank->id, 'starts_on' => today()->startOfMonth()->toDateString(), 'ends_on' => today()->toDateString(),
        'statement_opening_balance' => 100, 'statement_closing_balance' => 100, 'transactions' => TreasuryTransaction::where('treasury_account_id', $this->bank->id)->pluck('id')->all()]);
    // A fixed asset with its depreciation and an accounting period.
    $asset = FixedAsset::create(['code' => 'IMM-ESSAI', 'name' => 'Ordinateur', 'category' => AssetCategory::Equipment, 'acquisition_date' => today()->subMonths(3)->startOfMonth(), 'in_service_date' => today()->subMonths(3)->startOfMonth(),
        'acquisition_cost' => 1200, 'residual_value' => 0, 'currency' => 'USD', 'useful_life_months' => 12, 'status' => AssetStatus::Active, 'created_by' => $this->admin->id]);
    $this->post(route('fixed-assets.depreciations.store', $asset), ['through_date' => today()->toDateString()])->assertRedirect();
    $this->post(route('accounting.periods.store'), ['name' => 'Exercice essai', 'starts_on' => today()->subYear()->startOfYear()->toDateString(), 'ends_on' => today()->subYear()->endOfYear()->toDateString()]);

    expect(CreditNote::count())->toBe(1)->and(DB::table('fixed_asset_depreciations')->count())->toBeGreaterThan(0)
        ->and(DB::table('invoice_deductions')->count())->toBe(1)->and(DB::table('expense_payments')->count())->toBe(1);

    $this->post(route('administration.data.real-start'), realStartForm())->assertSessionHasNoErrors()->assertSessionHas('success');

    foreach (['quotes', 'quote_lines', 'invoices', 'invoice_lines', 'invoice_deductions', 'credit_notes', 'credit_note_lines', 'payments',
        'expenses', 'expense_payments', 'treasury_transactions', 'bank_reconciliations', 'accounting_entries', 'fixed_assets',
        'fixed_asset_depreciations', 'accounting_periods'] as $table) {
        expect(DB::table($table)->where('company_id', $this->company->id)->count())->toBe(0, "{$table} n’est pas vide");
    }
    expect(DB::table('accounting_entry_lines')->count())->toBe(0)
        ->and(DB::table('bank_reconciliation_transactions')->count())->toBe(0)
        ->and(Party::count())->toBe(1);
});

it('works for a company without treasury accounts', function () {
    DB::table('treasury_transactions')->delete();
    DB::table('payments')->update(['treasury_account_id' => null]);
    TreasuryAccount::query()->delete();

    $form = realStartForm();
    unset($form['accounts']);
    $this->post(route('administration.data.real-start'), $form)->assertSessionHasNoErrors()->assertSessionHas('success');

    expect($this->company->refresh()->real_started_at)->not->toBeNull()->and(Invoice::count())->toBe(0);
});

it('refuses a wrong confirmation without touching the data', function (array $overrides, string $field) {
    $this->post(route('administration.data.real-start'), realStartForm($overrides))->assertSessionHasErrors($field);

    expect($this->company->refresh()->real_started_at)->toBeNull()->and(Invoice::count())->toBe(1);
})->with([
    'wrong company name' => [['company_name' => 'Autre société'], 'company_name'],
    'wrong password' => [['password' => 'mauvais'], 'password'],
    'archive not confirmed' => [['archive_confirmed' => '0'], 'archive_confirmed'],
    'future date' => [['start_date' => '2099-01-01'], 'start_date'],
    'kept account without balance' => [['accounts' => [1 => ['opening_balance' => '']]], 'accounts.1.opening_balance'],
]);

it('requires at least one kept treasury account', function () {
    $form = realStartForm();
    $form['accounts'][$this->bank->id]['keep'] = '0';

    $this->post(route('administration.data.real-start'), $form)->assertSessionHasErrors('accounts');
    expect(Invoice::count())->toBe(1);
});

it('can be done only once', function () {
    $this->post(route('administration.data.real-start'), realStartForm())->assertSessionHas('success');

    // The acting user caches its company between test requests; a browser gets a fresh one.
    $this->admin->unsetRelation('company');
    $this->post(route('administration.data.real-start'), realStartForm())->assertStatus(409);
    $this->get(route('administration.data.show'))->assertOk()->assertSee('Télécharger l’archive des essais');
    $this->get(route('administration.data.real-start.archive'))->assertOk()->assertDownload();
});

it('shows a French message when the password is wrong', function () {
    $this->post(route('administration.data.real-start'), realStartForm(['password' => 'mauvais']))
        ->assertSessionHasErrors(['password' => 'Le mot de passe est incorrect.']);
});

it('tells the user to reload when the treasury accounts changed meanwhile', function () {
    $form = realStartForm();
    TreasuryAccount::create(['name' => 'Nouveau compte', 'type' => TreasuryAccountType::Bank, 'currency' => 'CDF', 'opening_balance' => 0, 'is_active' => true, 'created_by' => $this->admin->id]);

    $new = TreasuryAccount::latest('id')->first();
    $this->post(route('administration.data.real-start'), $form)
        ->assertSessionHasErrors(["accounts.{$new->id}" => 'La liste des comptes de trésorerie a changé. Rechargez la page puis recommencez.']);
    expect(Invoice::count())->toBe(1)->and(TreasuryAccount::count())->toBe(3);
});

it('shows the account list error on the page', function () {
    $form = realStartForm();
    TreasuryAccount::create(['name' => 'Nouveau compte', 'type' => TreasuryAccountType::Bank, 'currency' => 'CDF', 'opening_balance' => 0, 'is_active' => true, 'created_by' => $this->admin->id]);

    $this->followingRedirects()->from(route('administration.data.show'))
        ->post(route('administration.data.real-start'), $form)
        ->assertOk()
        ->assertSee('La liste des comptes de trésorerie a changé. Rechargez la page puis recommencez.')
        ->assertSee('Nouveau compte');
});
