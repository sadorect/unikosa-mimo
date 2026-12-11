<?php

namespace Tests\Feature;

use App\Filament\Pages\ImportMembers;
use App\Models\Chapter;
use App\Models\Set;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;
use Tests\TestCase;

class ImportMembersPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $super = User::factory()->create(['status' => 'approved']);
        $super->assignRole('super_admin');
        $this->actingAs($super);

        Set::create(['name' => 'Set of 2005', 'year' => 2005]);
        Chapter::create(['name' => 'Lagos Chapter', 'country' => 'Nigeria']);
    }

    private function csv(string $body): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('members.csv', $body);
    }

    private function upload(string $body)
    {
        return Livewire::test(ImportMembers::class)->set('data.file', [$this->csv($body)]);
    }

    public function test_columns_are_matched_from_the_header_and_rows_are_checked(): void
    {
        User::factory()->create(['email' => 'taken@example.test']);

        $page = $this->upload(implode("\n", [
            'Full Name,Email,Graduating Set,Chapter',
            'Ada Nwosu,ada@example.test,Set of 2005,Lagos',
            'Bola Ade,taken@example.test,2005,',
            'No Email,,2005,',
            'Dupe One,ada@example.test,2005,',
        ]));

        $page->assertSet('totalRows', 4)->assertSet('validRows', 1)->assertSet('skippedRows', 3);
        $this->assertSame(0, $page->get('data.mapping.name'));
        $this->assertSame(1, $page->get('data.mapping.email'));
        $this->assertContains('Email already exists', $page->get('errors')[1]);
        $this->assertContains('Email is required', $page->get('errors')[2]);
        $this->assertStringContainsString('repeated', $page->get('errors')[3][0]);
    }

    public function test_importing_creates_approved_unclaimed_members_in_their_set_and_chapter(): void
    {
        $this->upload("Full Name,Email,Graduating Set,Chapter,Phone\nAda Nwosu,ADA@example.test,Set of 2005,Lagos,0801\nBola Ade,bola@example.test,2005,,\n")
            ->call('importMembers')
            ->assertSet('importedCount', 2)
            ->assertSet('importComplete', true);

        $ada = User::where('email', 'ada@example.test')->firstOrFail();
        $this->assertSame('approved', $ada->status);
        $this->assertTrue((bool) $ada->imported);
        $this->assertFalse((bool) $ada->account_claimed);
        $this->assertSame('Set of 2005', $ada->graduatingSet->name);
        $this->assertSame('Lagos Chapter', $ada->chapter->name);
        $this->assertSame('Set of 2005', User::where('email', 'bola@example.test')->first()->graduatingSet->name, 'a plain year finds the set');
    }

    public function test_bad_rows_are_skipped_and_the_rest_still_import(): void
    {
        $this->upload("Name,Email\nGood One,good@example.test\nBad Email,not-an-email\n")
            ->call('importMembers')
            ->assertSet('importedCount', 1);

        $this->assertDatabaseHas('users', ['email' => 'good@example.test']);
        $this->assertDatabaseMissing('users', ['name' => 'Bad Email']);
    }

    public function test_without_matching_name_and_email_columns_nothing_imports(): void
    {
        $this->upload("Surname,Mail\nAda,ada@example.test\n")
            ->assertSet('validRows', 0)
            ->call('importMembers')
            ->assertSet('importedCount', 0);

        $this->assertDatabaseMissing('users', ['email' => 'ada@example.test']);
    }

    public function test_the_import_is_written_to_the_audit_log(): void
    {
        $this->upload("Name,Email\nGood One,good@example.test\n")->call('importMembers');

        $this->assertDatabaseHas('activity_log', ['log_name' => 'members', 'event' => 'import.members']);
    }

    public function test_the_upload_is_not_kept_on_disk(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');

        $this->upload("Name,Email\nGood One,good@example.test\n")->call('importMembers');

        $this->assertSame([], \Illuminate\Support\Facades\Storage::disk('local')->allFiles());
    }
}
