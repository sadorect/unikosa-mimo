<?php

namespace Tests\Feature;

use App\Filament\Resources\UserResource;
use App\Filament\Resources\UserResource\Pages\ListUsers;
use App\Models\Chapter;
use App\Models\EmailTemplate;
use App\Models\Set;
use App\Models\User;
use App\Notifications\ClaimInvitationNotification;
use App\Support\AlumniRegistrationImport;
use Database\Seeders\EmailTemplatesSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class AlumniRegistrationImportTest extends TestCase
{
    use RefreshDatabase;

    private const HEADERS = [
        'Timestamp', 'Email Address', 'Full Name (as known in school)  ', 'Gender', 'Phone Number (WhatsApp line) ',
        'School Name Attended  ', 'Year of Entry  ', 'Year of Graduation  ', 'Set Name', 'Do you belong to a Set WhatsApp Group?  ',
        'Set Representative (if known)  ', 'State of Residence/Country ', 'City/Area', 'Alumni Chapter (if applicable)  ',
        'Do you consent to being added to the Alumni WhatsApp Community? ', 'Do you want to receive official announcements in the Alumni WhatsApp Channel?',
        'How would you like to engage with the Alumni Association?  ', 'Consent  ', 'Hall of Residence',
    ];

    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        foreach ([1991, 1992, 1997] as $year) {
            Set::create(['name' => "Set of {$year}", 'year' => $year]);
        }
        Chapter::create(['name' => 'UK Chapter', 'country' => 'United Kingdom', 'city' => 'London']);
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }
        parent::tearDown();
    }

    private function row(array $over = []): array
    {
        $row = array_merge([
            'ts' => '1/24/2026 12:43:36', 'email' => 'ade@example.com', 'name' => 'Bello Adebayo', 'gender' => 'Male',
            'phone' => '08000000001', 'school' => 'Unity Secondary School Ikere Ekiti', 'entry' => '1991', 'grad' => '1997',
            'set' => 'Class of 1997', 'wa' => 'Yes', 'rep' => 'Sample Rep', 'res' => 'Lagos/Nigeria', 'city' => 'Ikeja',
            'chapter' => 'Lagos chapter', 'community' => 'Yes', 'channel' => 'Yes', 'engage' => 'Events, Mentorship',
            'consent' => 'I confirm', 'hall' => 'Ogoga',
        ], $over);

        return array_values($row);
    }

    private function sheet(array $rows): string
    {
        $book = new Spreadsheet();
        $book->getActiveSheet()->setTitle('Form Responses 1')->fromArray(array_merge([self::HEADERS], $rows), null, 'A1', true);
        $file = tempnam(sys_get_temp_dir(), 'regimport') . '.xlsx';
        (new Xlsx($book))->save($file);
        $this->files[] = $file;

        return $file;
    }

    public function test_plan_normalises_a_response_without_writing(): void
    {
        $file = $this->sheet([$this->row(['name' => 'OKONJO, TEMITOPE', 'hall' => 'Afolabi-Ajayi House', 'grad' => '92', 'set' => 'Unique 92'])]);

        $import = (new AlumniRegistrationImport($file))->plan();

        $this->assertCount(1, $import->people);
        $p = $import->people[0];
        $this->assertSame('Okonjo, Temitope', $p['name']);
        $this->assertSame('male', $p['gender']);
        $this->assertSame('Afolabi Ajayi', $p['house']);
        $this->assertSame(Set::where('year', 1992)->value('id'), $p['graduating_set_id']);
        $this->assertSame('Nigeria', $p['country']);
        $this->assertSame('Lagos Chapter', $p['chapter_name']);
        $this->assertSame(['Events', 'Mentorship'], $p['meta']['engagement_interests']);
        $this->assertSame(0, User::count());
        $this->assertSame(1, Chapter::count());
    }

    public function test_chapter_follows_where_people_live_not_what_they_typed(): void
    {
        $file = $this->sheet([
            $this->row(['email' => 'uk@example.com', 'res' => 'United Kingdom', 'city' => 'Bristol', 'chapter' => 'Lagos Chapter']),
            $this->row(['email' => 'ota@example.com', 'res' => 'Lagos/Nigeria', 'city' => 'Ota', 'chapter' => 'Lagos chapter']),
            $this->row(['email' => 'abj@example.com', 'res' => 'FCT', 'city' => 'Kubwa', 'chapter' => 'Abuja']),
            $this->row(['email' => 'se@example.com', 'res' => 'Sweden', 'city' => 'Malmö', 'chapter' => 'Not applicable']),
            $this->row(['email' => 'ekiti@example.com', 'res' => 'Èkìtì/ Nigeria', 'city' => 'Ado Ekiti', 'chapter' => 'Èkìtì chapter']),
            $this->row(['email' => 'nowhere@example.com', 'res' => 'Nigeria', 'city' => 'Nigeria', 'chapter' => 'Nil']),
        ]);

        $people = collect((new AlumniRegistrationImport($file))->plan()->people)->keyBy('email');

        $this->assertSame('UK Chapter', $people['uk@example.com']['chapter_name']);
        $this->assertSame('Ogun Chapter', $people['ota@example.com']['chapter_name']);
        $this->assertSame('Abuja (FCT) Chapter', $people['abj@example.com']['chapter_name']);
        $this->assertSame('Sweden Chapter', $people['se@example.com']['chapter_name']);
        $this->assertSame('Ekiti Chapter', $people['ekiti@example.com']['chapter_name']);
        $this->assertNull($people['nowhere@example.com']['chapter_name']);
        $this->assertContains('could not tell the Nigerian state', $people['nowhere@example.com']['flags']);
    }

    public function test_repeat_submissions_keep_the_newest_and_existing_members_are_skipped(): void
    {
        User::factory()->create(['email' => 'Taken@Example.com']);
        $file = $this->sheet([
            $this->row(['ts' => '1/24/2026 10:00:00', 'email' => 'Twice@example.com', 'name' => 'Old Name']),
            $this->row(['ts' => '1/25/2026 10:00:00', 'email' => 'twice@example.com', 'name' => 'New Name']),
            $this->row(['ts' => '1/26/2026 10:00:00', 'email' => 'twice@example.com', 'name' => 'Unity Secondary School Ikere Ekiti']),
            $this->row(['email' => 'taken@example.com']),
            $this->row(['email' => 'not-an-email']),
        ]);

        $import = (new AlumniRegistrationImport($file))->plan();

        $this->assertCount(1, $import->people);
        $this->assertSame('twice@example.com', $import->people[0]['email']);
        $this->assertSame('New Name', $import->people[0]['name']);
        $this->assertSame(3, $import->people[0]['meta']['times_submitted']);
        $this->assertEqualsCanonicalizing(['already on the platform', 'no valid email'], array_column($import->skipped, 'reason'));
    }

    public function test_commit_creates_approved_unclaimed_members_once(): void
    {
        $file = $this->sheet([
            $this->row(['email' => 'a@example.com', 'city' => 'Ikeja']),
            $this->row(['email' => 'b@example.com', 'city' => 'Lekki']),
            $this->row(['email' => 'c@example.com', 'res' => 'UK', 'city' => 'London']),
        ]);

        $result = (new AlumniRegistrationImport($file))->plan()->commit();

        $this->assertSame(3, $result['members']);
        $this->assertSame(['Lagos Chapter'], $result['chapters']);
        $lagos = Chapter::where('name', 'Lagos Chapter')->firstOrFail();
        $this->assertSame('Nigeria', $lagos->country);

        $a = User::where('email', 'a@example.com')->firstOrFail();
        $this->assertSame('approved', $a->status);
        $this->assertTrue($a->imported);
        $this->assertFalse($a->account_claimed);
        $this->assertNull($a->password);
        $this->assertNotNull($a->imported_at);
        $this->assertSame($lagos->id, $a->chapter_id);
        $this->assertSame('Unity Secondary School Ikere Ekiti', $a->import_meta['school_attended']);
        $this->assertSame(Chapter::where('name', 'UK Chapter')->value('id'), User::where('email', 'c@example.com')->value('chapter_id'));

        // The form answers never leave through serialisation.
        $this->assertArrayNotHasKey('import_meta', $a->toArray());

        // Running again adds nobody and no chapters.
        $again = (new AlumniRegistrationImport($file))->plan();
        $this->assertCount(0, $again->people);
        $again->commit();
        $this->assertSame(3, User::where('imported', true)->count());
        $this->assertSame(1, Chapter::where('name', 'Lagos Chapter')->count());
    }

    public function test_command_is_a_dry_run_unless_told_to_commit(): void
    {
        $file = $this->sheet([$this->row()]);
        $report = tempnam(sys_get_temp_dir(), 'regreport');
        $this->files[] = $report;

        $this->artisan('members:import-registrations', ['file' => $file, '--report' => $report])
            ->expectsOutputToContain('DRY RUN')
            ->assertSuccessful();
        $this->assertSame(0, User::count());
        $this->assertStringContainsString('ade@example.com', file_get_contents($report));

        $this->artisan('members:import-registrations', ['file' => $file, '--report' => $report, '--commit' => true])
            ->expectsOutputToContain('Created 1 members')
            ->assertSuccessful();
        $this->assertSame(1, User::where('imported', true)->count());
    }

    public function test_claimed_member_can_download_their_form_answers(): void
    {
        $file = $this->sheet([$this->row()]);
        (new AlumniRegistrationImport($file))->plan()->commit();
        $user = User::where('email', 'ade@example.com')->firstOrFail();
        $user->forceFill(['account_claimed' => true, 'password' => 'secret-password'])->save();
        $user->assignRole('member');

        $this->actingAs($user)->get(route('profile.export.download'))
            ->assertOk()
            ->assertJsonPath('registration_form_answers.year_of_entry', '1991');
    }

    // ---- claim invitations --------------------------------------------

    private function superAdmin(): User
    {
        $admin = User::factory()->create(['status' => 'approved']);
        $admin->assignRole('super_admin');

        return $admin;
    }

    private function imported(array $over = []): User
    {
        return User::factory()->create(array_merge([
            'imported' => true, 'account_claimed' => false, 'password' => null, 'status' => 'approved',
        ], $over));
    }

    public function test_invitation_uses_the_editable_template_and_links_to_the_claim_page(): void
    {
        // Put there by its migration.
        $this->assertTrue(EmailTemplate::where('key', 'claim_invitation')->exists());
        $member = $this->imported(['name' => 'Sample Member', 'email' => 'sample@example.com']);

        $mail = (new ClaimInvitationNotification())->toMail($member);

        $this->assertStringContainsString('profile is waiting', $mail->subject);
        $this->assertStringContainsString('sample@example.com', implode(' ', $mail->introLines));
        $this->assertSame(route('claim-profile.show'), $mail->actionUrl);
    }

    public function test_invitation_falls_back_when_the_template_is_deleted(): void
    {
        EmailTemplate::where('key', 'claim_invitation')->delete();
        $mail = (new ClaimInvitationNotification())->toMail($this->imported());

        $this->assertSame('Your alumni profile is waiting for you', $mail->subject);
        $this->assertSame(route('claim-profile.show'), $mail->actionUrl);
    }

    public function test_invitation_is_not_sent_once_the_profile_is_claimed(): void
    {
        $member = $this->imported();
        $notification = new ClaimInvitationNotification();
        $this->assertTrue($notification->shouldSend($member, 'mail'));

        $member->forceFill(['account_claimed' => true])->save();
        $this->assertFalse($notification->shouldSend($member, 'mail'));
    }

    public function test_bulk_invitation_skips_ineligible_members_and_spaces_the_rest(): void
    {
        Notification::fake();
        $this->actingAs($this->superAdmin());
        $fresh1 = $this->imported();
        $fresh2 = $this->imported();
        $already = $this->imported(['claim_invited_at' => now()->subDay()]);
        $claimed = $this->imported(['account_claimed' => true]);
        $signup = User::factory()->create(['status' => 'approved']);

        Livewire::test(ListUsers::class)
            ->callTableBulkAction('send_claim_invitations', [$fresh1, $fresh2, $already, $claimed, $signup])
            ->assertHasNoTableBulkActionErrors();

        Notification::assertSentTo([$fresh1, $fresh2], ClaimInvitationNotification::class);
        Notification::assertNotSentTo([$already, $claimed, $signup], ClaimInvitationNotification::class);
        $this->assertNotNull($fresh1->fresh()->claim_invited_at);
        $this->assertNull($claimed->fresh()->claim_invited_at);

        $delays = [];
        Notification::assertSentTo($fresh2, ClaimInvitationNotification::class, function ($n) use (&$delays) {
            $delays[] = $n->delay;

            return true;
        });
        $this->assertTrue($delays[0]->greaterThan(now()->addSeconds(UserResource::INVITE_SPACING_SECONDS - 5)));
    }

    public function test_row_action_resends_and_is_super_admin_only(): void
    {
        Notification::fake();
        $member = $this->imported(['claim_invited_at' => now()->subWeek()]);

        $this->actingAs($this->superAdmin());
        Livewire::test(ListUsers::class)->callTableAction('send_claim_invitation', $member);
        Notification::assertSentTo($member, ClaimInvitationNotification::class);
        $this->assertTrue($member->fresh()->claim_invited_at->isToday());

        $coordinator = User::factory()->create(['status' => 'approved']);
        $coordinator->givePermissionTo('manage members');
        $this->actingAs($coordinator);
        $this->assertFalse(UserResource::canInvite($member));
    }

    public function test_reseeding_keeps_a_single_claim_invitation_template(): void
    {
        $this->seed(EmailTemplatesSeeder::class);

        $this->assertSame(1, EmailTemplate::where('key', 'claim_invitation')->count());
    }
}
