<?php

namespace Tests\Feature;

use App\Models\AlumniJob;
use App\Models\JobApplication;
use App\Models\User;
use App\Support\CvStore;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PrivateCvTest extends TestCase
{
    use RefreshDatabase;

    private User $poster;

    private User $applicant;

    private AlumniJob $job;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);

        // Real disks in a scratch folder, so permissions are real too.
        $root = sys_get_temp_dir().'/cv-test-'.uniqid();
        config([
            'filesystems.disks.local.root' => "{$root}/private",
            'filesystems.disks.public.root' => "{$root}/public",
            'filesystems.media_disk' => 'public',
        ]);
        Storage::forgetDisk(['local', 'public']);
        $this->beforeApplicationDestroyed(fn () => (new \Illuminate\Filesystem\Filesystem)->deleteDirectory($root));

        $this->poster = $this->member();
        $this->applicant = $this->member(['name' => 'Ada Obi']);
        $this->job = AlumniJob::create(['user_id' => $this->poster->id, 'title' => 'J', 'description' => 'D', 'type' => 'remote', 'status' => 'approved']);
    }

    private function member(array $attributes = [], string $role = 'member'): User
    {
        $user = User::factory()->create($attributes + ['status' => 'approved']);
        $user->assignRole($role);

        return $user;
    }

    private function apply(): JobApplication
    {
        $this->actingAs($this->applicant)
            ->post("/jobs/{$this->job->id}/apply", ['cv' => UploadedFile::fake()->create('my cv.pdf', 20, 'application/pdf')])
            ->assertSessionHasNoErrors();

        return JobApplication::firstOrFail();
    }

    private function url(JobApplication $application, ?AlumniJob $job = null): string
    {
        return '/jobs/'.($job ?? $this->job)->id."/applications/{$application->id}/cv";
    }

    private function mode(string $path): int
    {
        clearstatcache();

        return fileperms(CvStore::disk()->path($path)) & 0777;
    }

    public function test_a_new_cv_is_stored_privately_and_readable_by_the_web_group(): void
    {
        $application = $this->apply();

        $this->assertMatchesRegularExpression('~^cvs/\d+/[A-Za-z0-9]+\.pdf$~', $application->cv_path);
        CvStore::disk()->assertExists($application->cv_path);
        $this->assertSame([], Storage::disk('public')->allFiles());
        $this->assertSame(0660, $this->mode($application->cv_path));
        $this->assertSame(0770, $this->mode(dirname($application->cv_path)));
        $this->assertSame(0770, $this->mode('cvs'));
    }

    public function test_poster_applicant_and_job_admin_can_download(): void
    {
        $application = $this->apply();
        $admin = $this->member(role: 'super_admin');

        foreach ([$this->poster, $this->applicant, $admin] as $user) {
            $response = $this->actingAs($user)->get($this->url($application))->assertOk()
                ->assertDownload('cv-ada-obi.pdf')->assertHeader('X-Content-Type-Options', 'nosniff');
            $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        }
    }

    public function test_nobody_else_can_download(): void
    {
        $application = $this->apply();

        auth()->logout();
        $this->get($this->url($application))->assertRedirect(route('login'));

        $this->actingAs($this->member())->get($this->url($application))->assertNotFound();
        $pending = $this->member(['status' => 'pending']);
        $this->actingAs($pending)->get($this->url($application))->assertRedirect(route('account.pending'));

        // Owning some other job does not open this one's files through its id.
        $other = $this->member();
        $theirs = AlumniJob::create(['user_id' => $other->id, 'title' => 'T', 'description' => 'D', 'type' => 'remote', 'status' => 'approved']);
        $this->actingAs($other)->get($this->url($application, $theirs))->assertNotFound();
    }

    public function test_the_frameworks_own_file_route_refuses_unsigned_requests(): void
    {
        $application = $this->apply();

        auth()->logout();
        $response = $this->get('/storage/'.$application->cv_path);

        $this->assertContains($response->getStatusCode(), [403, 404]);
    }

    public function test_the_applications_page_links_to_the_route_and_hides_the_path(): void
    {
        $application = $this->apply();

        $response = $this->actingAs($this->poster)->get("/jobs/{$this->job->id}/applications")->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('job.applications.0.cv_url', url($this->url($application)))
                ->missing('job.applications.0.cv_path'));

        $this->assertStringNotContainsString(basename($application->cv_path), $response->getContent());
    }

    public function test_a_path_outside_the_cv_folder_is_never_served(): void
    {
        $application = $this->apply();
        CvStore::disk()->put('loans/secret.pdf', 'x');

        foreach (['loans/secret.pdf', 'cvs/../loans/secret.pdf', 'cvs/1/gone.pdf', 'https://example.com/storage/cvs/1/a.pdf'] as $path) {
            $application->forceFill(['cv_path' => $path])->save();
            $this->actingAs($this->poster)->get($this->url($application))->assertNotFound();
        }
    }

    private function oldStyle(): JobApplication
    {
        Storage::disk('public')->put('cvs/9/old.docx', 'OLD-CV');
        Storage::disk('public')->put('cvs/9/orphan.pdf', 'ORPHAN');
        Storage::disk('public')->put('gallery/keep.jpg', 'KEEP');

        return JobApplication::create(['job_id' => $this->job->id, 'user_id' => $this->applicant->id, 'cv_path' => Storage::disk('public')->url('cvs/9/old.docx')]);
    }

    public function test_the_command_moves_old_cvs_and_orphans_and_can_run_twice(): void
    {
        $application = $this->oldStyle();

        $this->artisan('cvs:make-private', ['--dry-run' => true])->assertSuccessful();
        Storage::disk('public')->assertExists('cvs/9/old.docx');
        $this->assertStringContainsString('/storage/', $application->fresh()->cv_path);

        $this->artisan('cvs:make-private')->assertSuccessful();
        $this->artisan('cvs:make-private')->assertSuccessful();

        $this->assertSame('cvs/9/old.docx', $application->fresh()->cv_path);
        $this->assertSame([], Storage::disk('public')->allFiles('cvs'));
        Storage::disk('public')->assertExists('gallery/keep.jpg');
        $this->assertSame('OLD-CV', CvStore::disk()->get('cvs/9/old.docx'));
        CvStore::disk()->assertExists('cvs/9/orphan.pdf');
        $this->assertSame(0660, $this->mode('cvs/9/old.docx'));
        $this->actingAs($this->poster)->get($this->url($application))->assertOk();
    }

    public function test_the_command_changes_nothing_if_it_cannot_delete_the_public_copy(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('Root can delete from any folder.');
        }

        $application = $this->oldStyle();
        $url = $application->cv_path;
        $folder = Storage::disk('public')->path('cvs/9');
        chmod($folder, 0555);

        try {
            $this->artisan('cvs:make-private')->assertFailed();
        } finally {
            chmod($folder, 0755);
        }

        $this->assertSame($url, $application->fresh()->cv_path);
        $this->assertSame([], CvStore::disk()->allFiles());
        Storage::disk('public')->assertExists('cvs/9/old.docx');
    }

    public function test_the_command_reverses_for_a_rollback(): void
    {
        $application = $this->oldStyle();
        $url = $application->cv_path;
        $this->artisan('cvs:make-private')->assertSuccessful();

        $this->artisan('cvs:make-private', ['--reverse' => true])->assertSuccessful();

        $this->assertSame($url, $application->fresh()->cv_path);
        $this->assertSame('OLD-CV', Storage::disk('public')->get('cvs/9/old.docx'));
        $this->assertSame([], CvStore::disk()->allFiles('cvs'));
    }

    public function test_the_command_reports_a_missing_file(): void
    {
        $application = $this->oldStyle();
        Storage::disk('public')->delete('cvs/9/old.docx');
        $url = $application->cv_path;

        $this->artisan('cvs:make-private')->assertFailed();
        $this->assertSame($url, $application->fresh()->cv_path);
    }
}
