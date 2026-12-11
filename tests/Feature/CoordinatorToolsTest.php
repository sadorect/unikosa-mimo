<?php

namespace Tests\Feature;

use App\Exports\SetMembersExport;
use App\Filament\Pages\MessageMySet;
use App\Filament\Resources\UserResource;
use App\Filament\Resources\UserResource\Pages\ListUsers;
use App\Jobs\SendCoordinatorDigest;
use App\Models\ProfilePrivacy;
use App\Models\Set;
use App\Models\User;
use App\Notifications\PendingApprovalsDigestNotification;
use App\Notifications\SetMessageNotification;
use App\Services\SetBroadcast;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class CoordinatorToolsTest extends TestCase
{
    use RefreshDatabase;

    protected Set $own;
    protected Set $other;
    protected User $coordinator;
    protected User $super;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $this->own = Set::create(['name' => 'Set of 2005', 'year' => 2005]);
        $this->other = Set::create(['name' => 'Set of 2010', 'year' => 2010]);

        $this->super = User::factory()->create(['status' => 'approved']);
        $this->super->assignRole('super_admin');

        $this->coordinator = User::factory()->create(['status' => 'approved', 'graduating_set_id' => $this->own->id]);
        $this->coordinator->assignRole('set_representative');
        $this->coordinator->coordinatedSets()->attach($this->own->id);
    }

    private function member(Set $set, array $attrs = []): User
    {
        return User::factory()->create(array_merge(['status' => 'approved', 'graduating_set_id' => $set->id], $attrs));
    }

    // ── weekly digest ──────────────────────────────────────────────

    public function test_the_digest_lists_only_pending_signups_in_the_coordinators_sets(): void
    {
        Notification::fake();
        $mine = $this->member($this->own, ['status' => 'pending', 'name' => 'Waiting Own']);
        $this->member($this->other, ['status' => 'pending', 'name' => 'Waiting Other']);
        $this->member($this->own); // approved: not listed

        (new SendCoordinatorDigest)->handle();

        Notification::assertSentTo($this->coordinator, PendingApprovalsDigestNotification::class,
            fn ($n) => $n->total === 1 && $n->pending->first()->is($mine));
        Notification::assertNotSentTo($this->super, PendingApprovalsDigestNotification::class);
    }

    public function test_nothing_is_sent_when_nobody_is_waiting(): void
    {
        Notification::fake();
        $this->member($this->other, ['status' => 'pending']);

        (new SendCoordinatorDigest)->handle();

        Notification::assertNothingSent();
    }

    public function test_the_digest_email_names_the_people_waiting(): void
    {
        $pending = collect([$this->member($this->own, ['status' => 'pending', 'name' => 'Ada Waiting'])->load('graduatingSet')]);

        $mail = (new PendingApprovalsDigestNotification($pending, 1))->toMail($this->coordinator);

        $this->assertSame('1 member is waiting for your approval', $mail->subject);
        $this->assertStringContainsString('Ada Waiting', implode("\n", $mail->introLines));
    }

    public function test_the_digest_is_scheduled_for_monday_morning(): void
    {
        $event = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())
            ->first(fn ($e) => $e->description === 'coordinator-digest');

        $this->assertNotNull($event);
        $this->assertSame('30 8 * * 1', $event->expression);
    }

    // ── messaging a set ────────────────────────────────────────────

    public function test_a_coordinator_emails_their_set_but_not_other_sets_pending_or_opted_out_members(): void
    {
        Notification::fake();
        $a = $this->member($this->own);
        $b = $this->member($this->own);
        $optedOut = $this->member($this->own);
        ProfilePrivacy::create(['user_id' => $optedOut->id, 'notify_set_messages' => false]);
        $pending = $this->member($this->own, ['status' => 'pending']);
        $stranger = $this->member($this->other);

        $result = SetBroadcast::send($this->coordinator, $this->own, 'Reunion', "First paragraph\n\nSecond paragraph");

        $this->assertSame(['sent' => 2, 'opted_out' => 1], $result);
        foreach ([$a, $b] as $user) {
            Notification::assertSentTo($user, SetMessageNotification::class);
        }
        foreach ([$optedOut, $pending, $stranger, $this->coordinator] as $user) {
            Notification::assertNotSentTo($user, SetMessageNotification::class);
        }
    }

    public function test_the_email_carries_the_set_subject_and_replies_to_the_coordinator(): void
    {
        $member = $this->member($this->own);

        $mail = (new SetMessageNotification($this->own, $this->coordinator, 'Reunion', "One\n\nTwo"))->toMail($member);

        $this->assertSame('[Set of 2005] Reunion', $mail->subject);
        $this->assertSame([[$this->coordinator->email, $this->coordinator->name]], $mail->replyTo);
        $this->assertStringContainsString('Two', implode("\n", $mail->introLines));
    }

    public function test_a_copy_can_go_to_the_sender(): void
    {
        Notification::fake();
        $this->member($this->own);

        $result = SetBroadcast::send($this->coordinator, $this->own, 'Hi', 'Body', copyToSender: true);

        $this->assertSame(2, $result['sent']);
        Notification::assertSentTo($this->coordinator, SetMessageNotification::class);
    }

    public function test_emails_are_spaced_out(): void
    {
        Notification::fake();
        $this->member($this->own);
        $this->member($this->own);
        $this->member($this->own);

        SetBroadcast::send($this->coordinator, $this->own, 'Hi', 'Body');

        $delays = Notification::sent(User::find(User::where('graduating_set_id', $this->own->id)->whereKeyNot($this->coordinator->id)->pluck('id')->last()), SetMessageNotification::class);
        $this->assertCount(1, $delays);
        $this->assertNotNull($delays->first()->delay);
    }

    public function test_a_coordinator_cannot_write_to_a_set_they_do_not_coordinate(): void
    {
        Notification::fake();
        $this->member($this->other);

        $this->expectException(AuthorizationException::class);

        SetBroadcast::send($this->coordinator, $this->other, 'Hi', 'Body');
    }

    public function test_a_super_admin_may_write_to_any_set(): void
    {
        Notification::fake();
        $this->member($this->other);

        $this->assertSame(1, SetBroadcast::send($this->super, $this->other, 'Hi', 'Body')['sent']);
    }

    public function test_a_set_can_only_be_written_to_a_few_times_a_day(): void
    {
        Notification::fake();
        $this->member($this->own);

        foreach (range(1, SetBroadcast::MAX_PER_DAY) as $i) {
            SetBroadcast::send($this->coordinator, $this->own, "Note {$i}", 'Body');
        }

        $this->expectException(ValidationException::class);
        SetBroadcast::send($this->coordinator, $this->own, 'One too many', 'Body');
    }

    public function test_every_message_is_in_the_audit_log(): void
    {
        Notification::fake();
        $this->member($this->own);

        SetBroadcast::send($this->coordinator, $this->own, 'Reunion', 'Body');

        $this->assertDatabaseHas('activity_log', ['log_name' => 'set-messages', 'causer_id' => $this->coordinator->id]);
    }

    public function test_the_message_page_is_for_coordinators_and_super_admins_only(): void
    {
        $plain = $this->member($this->own);
        $this->actingAs($plain)->get(MessageMySet::getUrl())->assertForbidden();

        $this->actingAs($this->coordinator)->get(MessageMySet::getUrl())->assertOk();
        $this->actingAs($this->super)->get(MessageMySet::getUrl())->assertOk();
    }

    public function test_sending_through_the_page_queues_the_emails(): void
    {
        Notification::fake();
        $member = $this->member($this->own);
        $this->actingAs($this->coordinator);

        Livewire::test(MessageMySet::class)
            ->assertFormSet(['set_id' => $this->own->id])
            ->fillForm(['subject' => 'Reunion', 'body' => 'See you there', 'copy_to_me' => false])
            ->call('send')
            ->assertHasNoFormErrors();

        Notification::assertSentTo($member, SetMessageNotification::class);
    }

    public function test_the_page_refuses_a_set_the_coordinator_does_not_coordinate(): void
    {
        Notification::fake();
        $this->member($this->other);
        $this->actingAs($this->coordinator);

        Livewire::test(MessageMySet::class)
            ->fillForm(['set_id' => $this->other->id, 'subject' => 'Hi', 'body' => 'Body'])
            ->call('send');

        Notification::assertNothingSent();
        $this->assertDatabaseMissing('activity_log', ['log_name' => 'set-messages']);
    }

    // ── export my set ──────────────────────────────────────────────

    public function test_the_export_holds_only_the_coordinators_sets_and_honours_privacy(): void
    {
        $shares = $this->member($this->own, ['name' => 'Shares All', 'phone' => '0801111', 'city' => 'Lagos', 'profession' => 'Engineer']);
        ProfilePrivacy::create(['user_id' => $shares->id, 'show_phone' => true, 'show_location' => true, 'show_profession' => true]);
        $private = $this->member($this->own, ['name' => 'Keeps Private', 'phone' => '0802222', 'city' => 'Abuja', 'profession' => 'Doctor']);
        ProfilePrivacy::create(['user_id' => $private->id, 'show_phone' => false, 'show_location' => false, 'show_profession' => false]);
        $this->member($this->other, ['name' => 'Other Set']);

        $this->actingAs($this->coordinator);
        $export = new SetMembersExport(UserResource::getEloquentQuery());
        $rows = $export->collection()->mapWithKeys(fn ($u) => [$u->name => $export->map($u)]);

        $this->assertArrayNotHasKey('Other Set', $rows->all());
        $this->assertContains('0801111', $rows['Shares All']);
        $this->assertContains('Lagos', $rows['Shares All']);
        $this->assertNotContains('0802222', $rows['Keeps Private']);
        $this->assertNotContains('Abuja', $rows['Keeps Private']);
        $this->assertNotContains('Doctor', $rows['Keeps Private']);
    }

    public function test_the_export_button_is_for_coordinators_not_super_admins(): void
    {
        $this->actingAs($this->coordinator);
        Livewire::test(ListUsers::class)->assertTableActionVisible('export_my_sets');

        $this->actingAs($this->super);
        Livewire::test(ListUsers::class)->assertTableActionHidden('export_my_sets');
    }

    public function test_exporting_is_logged(): void
    {
        $this->actingAs($this->coordinator);

        Livewire::test(ListUsers::class)->callTableAction('export_my_sets');

        $this->assertDatabaseHas('activity_log', ['log_name' => 'members', 'event' => 'export.set', 'causer_id' => $this->coordinator->id]);
    }

    // ── profile opt-out ────────────────────────────────────────────

    public function test_a_member_can_switch_set_messages_off(): void
    {
        $member = $this->member($this->own);

        $this->actingAs($member)->put(route('profile.privacy.update'), ['notify_set_messages' => false])->assertRedirect();

        $this->assertFalse((bool) $member->fresh()->profilePrivacy->notify_set_messages);
        $this->assertSame(0, SetBroadcast::recipientsQuery($this->own)->whereKey($member->id)->count());
    }
}
