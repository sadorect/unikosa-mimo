<?php

namespace Tests\Feature;

use App\Console\Commands\ImportDuesRecords;
use App\Filament\Pages\DuesSettings;
use App\Filament\Pages\MergeMembers;
use App\Filament\Resources\DuesBalanceResource;
use App\Filament\Resources\DuesBalanceResource\Pages\ListDuesBalances;
use App\Filament\Resources\DuesOpeningRecordResource\Pages\ListDuesOpeningRecords;
use App\Jobs\SendDuesReminders;
use App\Models\DuesLedgerEntry;
use App\Models\DuesOpeningRecord;
use App\Models\DuesRate;
use App\Models\Set;
use App\Models\User;
use App\Notifications\DuesReminderNotification;
use App\Services\DuesLedger;
use App\Support\Eligibility\Rules\DuesCurrentRule;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use InvalidArgumentException;
use Livewire\Livewire;
use Tests\TestCase;

class DuesLedgerTest extends TestCase
{
    use RefreshDatabase;

    private DuesLedger $ledger;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->travelTo('2026-06-15 12:00:00');
        $this->ledger = app(DuesLedger::class);
    }

    private function set(int $year): Set
    {
        return Set::firstOrCreate(['year' => $year], ['name' => "Set of {$year}"]);
    }

    private function member(int $year, array $attrs = []): User
    {
        return User::factory()->create($attrs + ['status' => 'approved', 'graduating_set_id' => $this->set($year)->id]);
    }

    private function naira(int $n): int
    {
        return $n * 100;
    }

    // --- The rule ------------------------------------------------------------

    public function test_charges_start_the_year_after_graduation(): void
    {
        // 1991: registration 2,000 + 1992..2017 at 200 (26 years) + 2018..2026 at 1,000 (9 years)
        $this->assertSame($this->naira(2000 + 26 * 200 + 9 * 1000), $this->ledger->balance($this->member(1991)));

        // 2017: nothing at 200 (first year is 2018) + 2018..2026
        $this->assertSame($this->naira(2000 + 9 * 1000), $this->ledger->balance($this->member(2017)));

        // 2026 graduates owe nothing until 2027.
        $this->assertSame(0, $this->ledger->balance($this->member(2026)));
    }

    public function test_the_rule_reproduces_the_2023_table(): void
    {
        // The association's table: total owed in 2023 by a member who never paid.
        $table = [1991 => 13200, 2001 => 11200, 2010 => 9400, 2017 => 8000, 2018 => 7000, 2021 => 4000];
        foreach ($table as $year => $total) {
            $charges = $this->ledger->expectedCharges($this->member($year), 2023);
            $this->assertSame($this->naira($total), array_sum(array_column($charges, 'amount')), "Set of {$year}");
        }
    }

    public function test_pending_rejected_and_setless_members_are_not_charged(): void
    {
        $this->assertSame(0, $this->ledger->balance($this->member(2000, ['status' => 'pending'])));
        $this->assertSame(0, $this->ledger->balance(User::factory()->create(['status' => 'approved'])));
    }

    public function test_approval_charges_and_rejection_removes_charges_but_keeps_payments(): void
    {
        $member = $this->member(2020, ['status' => 'pending']);
        $this->assertSame(0, $member->duesEntries()->count());

        $member->update(['status' => 'approved']);
        $this->assertSame($this->naira(2000 + 6 * 1000), $this->ledger->balance($member));

        $admin = User::factory()->create();
        $this->ledger->recordPayment($member, $this->naira(1000), '2026-06-01', 'bank_transfer', 'ZN123', null, $admin);

        $member->update(['status' => 'rejected']);
        $this->assertSame(-$this->naira(1000), $this->ledger->balance($member));
        $this->assertSame(1, $member->duesEntries()->count());
    }

    public function test_a_set_change_reworks_the_charges(): void
    {
        $member = $this->member(2020);
        $member->update(['graduating_set_id' => $this->set(2024)->id]);

        $this->assertSame($this->naira(2000 + 2 * 1000), $this->ledger->balance($member->fresh()));
    }

    public function test_sync_is_idempotent_and_the_new_year_adds_one_charge(): void
    {
        $member = $this->member(2020);
        $before = $member->duesEntries()->count();
        $this->ledger->sync($member);
        $this->ledger->sync($member);
        $this->assertSame($before, $member->duesEntries()->count());

        $this->travelTo('2027-01-01 00:30:00');
        $this->artisan('dues:sync')->assertSuccessful();
        $this->assertSame($this->naira(2000 + 7 * 1000), $this->ledger->balance($member));
    }

    public function test_a_rate_change_reworks_existing_charges(): void
    {
        $member = $this->member(2024);
        DuesRate::create(['from_year' => 2026, 'annual_amount' => $this->naira(2000)]);
        $this->ledger = app(DuesLedger::class); // fresh rate cache
        $this->ledger->sync($member);

        $this->assertSame($this->naira(2000 + 1000 + 2000), $this->ledger->balance($member));
    }

    // --- The 2022/23 list ----------------------------------------------------

    public function test_a_linked_record_sets_the_balance_at_the_end_of_2023(): void
    {
        $owing = $this->member(1991);
        $paid = $this->member(1991);
        $credit = $this->member(1991);

        foreach ([[$owing, 2000], [$paid, 0], [$credit, -2000]] as $i => [$member, $due]) {
            $record = DuesOpeningRecord::create(['set_year' => 1991, 'sn' => $i + 1, 'name' => $member->name, 'amount_due' => $this->naira($due)]);
            $this->ledger->link($record, $member, null);
        }

        // + 2024, 2025, 2026 at 1,000
        $this->assertSame($this->naira(2000 + 3000), $this->ledger->balance($owing));
        $this->assertSame($this->naira(3000), $this->ledger->balance($paid));
        $this->assertSame($this->naira(1000), $this->ledger->balance($credit));

        $record = DuesOpeningRecord::where('user_id', $paid->id)->first();
        $this->ledger->unlink($record, null);
        $this->assertSame($this->naira(2000 + 26 * 200 + 9 * 1000), $this->ledger->balance($paid));
    }

    public function test_a_record_cannot_be_linked_twice(): void
    {
        $a = $this->member(1991);
        $b = $this->member(1991);
        $r1 = DuesOpeningRecord::create(['set_year' => 1991, 'sn' => 1, 'name' => 'X', 'amount_due' => 0]);
        $r2 = DuesOpeningRecord::create(['set_year' => 1991, 'sn' => 2, 'name' => 'Y', 'amount_due' => 0]);
        $this->ledger->link($r1, $a, null);

        $this->expectException(InvalidArgumentException::class);
        $this->ledger->link($r2, $a, null);
    }

    public function test_names_match_strictly_and_loosely(): void
    {
        $this->assertTrue(ImportDuesRecords::sameName('Ojo Wuraola', 'Wuraola Ojo'));
        $this->assertTrue(ImportDuesRecords::sameName('Bode Adebote', 'Adebote Bode Olabamidele'));
        $this->assertFalse(ImportDuesRecords::sameName('Tope Olubusi', 'Temitope Olubusi'));
        $this->assertTrue(ImportDuesRecords::sameName('Tope Olubusi', 'Temitope Olubusi', true));
        $this->assertFalse(ImportDuesRecords::sameName('Olubusi', 'Temitope Olubusi', true));
        $this->assertFalse(ImportDuesRecords::sameName('Tajudeen Azeez', 'Azeez Rasheedat', true));
    }

    public function test_the_import_links_exact_matches_suggests_close_ones_and_leaves_doubles(): void
    {
        $exact = $this->member(1991, ['name' => 'Wuraola Salami']);
        $close = $this->member(1991, ['name' => 'Temitope Olubusi']);
        $this->member(1994, ['name' => 'Bola Akinsipe']);
        $this->member(1994, ['name' => 'Bola Akinsipe']);
        $otherSet = $this->member(1992, ['name' => 'Kemi Awelewa']);

        $csv = tempnam(sys_get_temp_dir(), 'dues');
        file_put_contents($csv, "set_year,sn,name,amount_due,note\n"
            . "1991,1,Salami Wuraola,0,\n"
            . "1991,2,Tope Olubusi,2000,\n"
            . "1991,3,Kemi Awelewa,0,\n"
            . "1994,1,Bola Akinsipe,0,\n"
            . "1991,4,Nobody Here,6600,check\n");

        $this->artisan('dues:import-records', ['file' => $csv, '--dry-run' => true])->assertSuccessful();
        $this->assertSame(0, DuesOpeningRecord::count());

        $this->artisan('dues:import-records', ['file' => $csv])->assertSuccessful();
        $this->assertSame(5, DuesOpeningRecord::count());

        $this->assertSame($exact->id, DuesOpeningRecord::where('sn', 1)->where('set_year', 1991)->value('user_id'));
        $suggested = DuesOpeningRecord::where('sn', 2)->where('set_year', 1991)->first();
        $this->assertNull($suggested->user_id);
        $this->assertSame($close->id, $suggested->suggested_user_id);
        $this->assertNull(DuesOpeningRecord::where('sn', 3)->value('user_id'), 'same name in another set is not linked');
        $this->assertNull(DuesOpeningRecord::where('set_year', 1994)->value('user_id'), 'two members share the name');
        $this->assertSame('check', DuesOpeningRecord::where('sn', 4)->value('note'));

        // The linked member's balance follows the list: paid to 2023, then 2024..2026.
        $this->assertSame($this->naira(3000), $this->ledger->balance($exact));
        // Not linked, so the rule alone: 1993..2017 at 200 + 2018..2026.
        $this->assertSame($this->naira(2000 + 25 * 200 + 9 * 1000), $this->ledger->balance($otherSet));

        // Re-running changes nothing.
        $this->artisan('dues:import-records', ['file' => $csv])->assertSuccessful();
        $this->assertSame(5, DuesOpeningRecord::count());
        $this->assertSame(1, DuesOpeningRecord::whereNotNull('user_id')->count());
        unlink($csv);
    }

    // --- Payments, adjustments, eligibility -----------------------------------

    public function test_payments_and_adjustments_move_the_balance_and_are_logged(): void
    {
        $member = $this->member(2024);
        $admin = User::factory()->create();
        $this->assertSame($this->naira(4000), $this->ledger->balance($member));

        $this->ledger->recordPayment($member, $this->naira(3000), '2026-05-02', 'bank_transfer', 'ZEN-1', 'May transfer', $admin);
        $this->ledger->recordAdjustment($member, -$this->naira(1000), 'Waived by EXCO', $admin);
        $this->assertSame(0, $this->ledger->balance($member));

        $this->assertDatabaseHas('activity_log', ['log_name' => 'dues', 'description' => 'Recorded a dues payment', 'causer_id' => $admin->id]);
        $this->assertDatabaseHas('activity_log', ['log_name' => 'dues', 'description' => 'Recorded a dues adjustment']);

        $this->expectException(InvalidArgumentException::class);
        $this->ledger->recordPayment($member, 0, '2026-05-02', 'bank_transfer', null, null, $admin);
    }

    public function test_dues_current_follows_the_ledger_balance(): void
    {
        $member = $this->member(2025);
        $rule = new DuesCurrentRule;
        $this->assertFalse($rule->passes($member, []));

        $this->ledger->recordPayment($member, $this->naira(3000), '2026-05-02', 'cash', null, null, $member);
        $this->assertTrue($rule->passes($member, []));
    }

    // --- Who sees what ---------------------------------------------------------

    public function test_a_member_sees_their_own_statement_and_bank_details(): void
    {
        $member = $this->member(2024);

        $this->actingAs($member)->get(route('payments.dues.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Payments/Dues')
                ->where('annual.balance', $this->naira(4000))
                ->where('annual.start_year', 2025)
                ->has('annual.statement', 3)
                ->where('bank.account_number', '1227893558')
                ->where('bank.contact_email', 'accounts@unikosa.org'));
    }

    public function test_finance_sees_everyone_and_a_coordinator_needs_the_set_permission(): void
    {
        $mine = $this->member(1999);
        $other = $this->member(2005);

        $finance = $this->member(1990);
        $finance->assignRole('finance_admin');
        $this->actingAs($finance);
        Livewire::test(ListDuesBalances::class)->assertCanSeeTableRecords([$mine, $other]);

        $coordinator = $this->member(1999);
        $coordinator->assignRole('set_representative');
        $this->set(1999)->coordinators()->attach($coordinator->id);
        $this->actingAs($coordinator)->get(DuesBalanceResource::getUrl())->assertForbidden();

        \Spatie\Permission\Models\Role::findByName('set_representative')->givePermissionTo('view set dues balances');
        $coordinator = $coordinator->fresh();
        $this->actingAs($coordinator);
        Livewire::test(ListDuesBalances::class)
            ->assertCanSeeTableRecords([$mine])
            ->assertCanNotSeeTableRecords([$other])
            ->assertTableActionHidden('recordPayment', $mine);

        $plain = $this->member(1999);
        $this->actingAs($plain)->get(DuesBalanceResource::getUrl())->assertForbidden();
    }

    public function test_finance_records_a_payment_from_the_admin(): void
    {
        $member = $this->member(2024);
        $finance = $this->member(1990);
        $finance->assignRole('finance_admin');
        $this->actingAs($finance);

        Livewire::test(ListDuesBalances::class)
            ->callTableAction('recordPayment', $member, [
                'amount' => 4000, 'paid_on' => '2026-06-01', 'method' => 'bank_transfer', 'reference' => 'ZEN-77',
            ])
            ->assertHasNoTableActionErrors();

        $this->assertSame(0, $this->ledger->balance($member));
        $this->assertSame($finance->id, DuesLedgerEntry::where('kind', 'payment')->value('recorded_by'));

        Livewire::test(ListDuesBalances::class)->mountTableAction('statement', $member)->assertSee('ZEN-77')->assertSee('Up to date');
    }

    public function test_the_list_page_confirms_a_suggestion(): void
    {
        $member = $this->member(1991, ['name' => 'Temitope Olubusi']);
        $record = DuesOpeningRecord::create(['set_year' => 1991, 'sn' => 5, 'name' => 'Tope Olubusi', 'amount_due' => $this->naira(2000), 'suggested_user_id' => $member->id]);

        $super = $this->member(1990);
        $super->assignRole('super_admin');
        $this->actingAs($super);

        Livewire::test(ListDuesOpeningRecords::class)
            ->assertCanSeeTableRecords([$record])
            ->callTableAction('confirmSuggestion', $record);

        $this->assertSame($member->id, $record->fresh()->user_id);
        $this->assertSame($this->naira(5000), $this->ledger->balance($member));
    }

    public function test_settings_change_rates_and_rework_balances(): void
    {
        $member = $this->member(2024);
        $super = $this->member(1990);
        $super->assignRole('super_admin');
        $this->actingAs($super);

        Livewire::test(DuesSettings::class)
            ->set('data.registration_fee', 3000)
            ->call('save');

        $this->assertSame($this->naira(3000 + 2000), $this->ledger->balance($member));
        $this->assertDatabaseHas('activity_log', ['log_name' => 'dues', 'description' => 'Changed dues settings']);
    }

    // --- Reminders and merges ----------------------------------------------------

    public function test_reminders_go_only_to_opened_accounts_that_owe(): void
    {
        Notification::fake();
        $owes = $this->member(2024, ['imported' => false]);
        $unclaimed = $this->member(2024, ['imported' => true, 'account_claimed' => false]);
        $paid = $this->member(2024, ['imported' => false]);
        $this->ledger->recordPayment($paid, $this->naira(4000), '2026-06-01', 'cash', null, null, $paid);

        (new SendDuesReminders)->handle($this->ledger);

        Notification::assertSentTo($owes, DuesReminderNotification::class, fn ($n) => $n->amount === $this->naira(4000));
        Notification::assertNotSentTo($unclaimed, DuesReminderNotification::class);
        Notification::assertNotSentTo($paid, DuesReminderNotification::class);
    }

    public function test_merging_members_keeps_the_duplicates_payments(): void
    {
        $primary = $this->member(2024);
        $duplicate = $this->member(2024);
        $this->ledger->recordPayment($duplicate, $this->naira(1000), '2026-06-01', 'cash', null, null, $duplicate);

        $super = $this->member(1990);
        $super->assignRole('super_admin');
        $this->actingAs($super);

        Livewire::test(MergeMembers::class)
            ->set('primaryId', $primary->id)
            ->set('duplicateId', $duplicate->id)
            ->call('mergeRecords');

        $this->assertSame($this->naira(3000), $this->ledger->balance($primary));
        $this->assertSame(0, DuesLedgerEntry::where('user_id', $duplicate->id)->count());
    }

    // --- Matching people who join after the import ------------------------------

    private function listEntry(int $year, int $sn, string $name, int $due): DuesOpeningRecord
    {
        return DuesOpeningRecord::create(['set_year' => $year, 'sn' => $sn, 'name' => $name, 'amount_due' => $this->naira($due)]);
    }

    public function test_approving_a_member_on_the_list_links_them(): void
    {
        $record = $this->listEntry(1994, 1, 'Dapo Olagunju', 0);
        $member = $this->member(1994, ['name' => 'Olagunju Dapo', 'status' => 'pending']);
        $this->assertNull($record->fresh()->user_id);

        $member->update(['status' => 'approved']);

        $this->assertSame($member->id, $record->fresh()->user_id);
        $this->assertSame($this->naira(3000), $this->ledger->balance($member)); // paid to 2023, then 2024..2026
        $this->assertDatabaseHas('activity_log', ['log_name' => 'dues', 'description' => 'Linked to the association dues record']);
    }

    public function test_claiming_an_account_looks_for_the_member_on_the_list(): void
    {
        $member = $this->member(1991, ['name' => 'Wuraola Salami', 'imported' => true, 'account_claimed' => false]);
        $record = $this->listEntry(1991, 36, 'Wuraola Salami', -2000);

        $member->update(['account_claimed' => true]);

        $this->assertSame($member->id, $record->fresh()->user_id);
        $this->assertSame($this->naira(1000), $this->ledger->balance($member));
    }

    public function test_a_close_name_is_only_suggested_and_another_set_is_ignored(): void
    {
        $record = $this->listEntry(1991, 5, 'Tope Olubusi', 2000);
        $elsewhere = $this->listEntry(1992, 1, 'Temitope Olubusi', 0);
        $member = $this->member(1991, ['name' => 'Temitope Olubusi']);

        $this->assertNull($record->fresh()->user_id);
        $this->assertSame($member->id, $record->fresh()->suggested_user_id);
        $this->assertNull($elsewhere->fresh()->suggested_user_id);
        $this->assertSame($this->naira(2000 + 26 * 200 + 9 * 1000), $this->ledger->balance($member));
    }

    public function test_two_members_with_the_listed_name_get_a_suggestion_not_a_link(): void
    {
        $first = $this->member(1994, ['name' => 'Bola Akinsipe']);
        $record = $this->listEntry(1994, 16, 'Bola Akinsipe', 0);
        $second = $this->member(1994, ['name' => 'Bola Akinsipe', 'status' => 'pending']);

        $second->update(['status' => 'approved']);

        $this->assertNull($record->fresh()->user_id);
        $this->assertSame($second->id, $record->fresh()->suggested_user_id);
    }

    public function test_finance_confirms_or_dismisses_suggestions_from_the_overview(): void
    {
        $a = $this->listEntry(1991, 5, 'Tope Olubusi', 2000);
        $b = $this->listEntry(1991, 10, 'Kunle Jegede', 2000);
        $tope = $this->member(1991, ['name' => 'Temitope Olubusi']);
        $this->member(1991, ['name' => 'Olakunle Jegede']);
        [$a, $b] = [$a->fresh(), $b->fresh()];

        $finance = $this->member(1990);
        $finance->assignRole('finance_admin');
        $plain = $this->member(1990);

        $this->actingAs($plain);
        $this->assertFalse(\App\Filament\Widgets\DuesMatchesTable::canView());

        $this->actingAs($finance);
        $this->assertTrue(\App\Filament\Widgets\DuesMatchesTable::canView());
        Livewire::test(\App\Filament\Widgets\DuesMatchesTable::class)
            ->assertCanSeeTableRecords([$a, $b])
            ->callTableAction('confirmSuggestion', $a)
            ->callTableAction('dismissSuggestion', $b);

        $this->assertSame($tope->id, $a->fresh()->user_id);
        $this->assertSame($this->naira(5000), $this->ledger->balance($tope));
        $this->assertNull($b->fresh()->suggested_user_id);
        $this->assertNull($b->fresh()->user_id);
        $this->assertFalse(\App\Filament\Widgets\DuesMatchesTable::canView());
    }
}
