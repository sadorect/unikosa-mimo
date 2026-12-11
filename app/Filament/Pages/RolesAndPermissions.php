<?php

namespace App\Filament\Pages;

use App\Filament\Concerns\SuperAdminOnlyPage;
use Filament\Forms;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Auth;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Lets a super admin choose which permissions each staff role carries.
 *
 * What it deliberately does NOT do: create or rename roles or permissions
 * (the code checks them by name), or touch super_admin (always everything, so
 * nobody can lock the platform out of its own admin).
 */
class RolesAndPermissions extends Page implements HasForms
{
    use InteractsWithForms;
    use SuperAdminOnlyPage;

    protected static ?string $navigationIcon = 'heroicon-o-shield-check';
    protected static ?string $navigationGroup = 'Settings';
    protected static ?int $navigationSort = 50;
    protected static ?string $title = 'Roles & Permissions';
    protected static ?string $slug = 'roles-and-permissions';
    protected static string $view = 'filament.pages.roles-and-permissions';

    /** Roles that are not editable here, and why. */
    public const LOCKED = [
        'super_admin' => 'Always holds every permission, so the platform can never be locked out of its own admin.',
        'member' => 'Ordinary members carry no admin permissions.',
    ];

    /** What each permission actually unlocks, in plain words. */
    public const DESCRIPTIONS = [
        'manage members' => 'Open the Users list (scoped to the sets the person coordinates) and approve or reject sign-ups. Editing and deleting users, export, merge and import stay super admin only.',
        'manage sets' => 'Create and edit graduating sets and appoint set coordinators.',
        'manage chapters' => 'Create and edit chapters and their heads.',
        'manage events' => 'Create and manage events, in the admin and on the public site.',
        'moderate events' => 'Approve or reject events submitted by members.',
        'manage blog' => 'Write and edit blog posts and categories.',
        'manage forum' => 'Moderate forum groups and posts.',
        'moderate content' => 'Moderate forum and blog content.',
        'manage jobs' => 'Edit and remove job listings.',
        'manage business listings' => 'Edit and remove business and service listings.',
        'manage gallery' => 'Manage photo albums.',
        'manage campaigns' => 'Create and manage fundraising campaigns.',
        'manage payments' => 'See and manage payments and dues.',
        'view financial reports' => 'See financial reports.',
        'manage settings' => 'Change site settings and edit email templates. Sensitive.',
        'manage elections' => 'Create elections and candidates.',
        'moderate elections' => 'Review election content and candidates.',
        'manage loans' => 'Administer loan programmes and loans.',
        'review loans' => 'Review and decide loan applications.',
        'disburse loans' => 'Release approved loan funds.',
        'publish loan defaults' => 'Publish a defaulter\'s name. A reputational sanction; normally super admin only.',
    ];

    public ?array $data = [];

    /** @return \Illuminate\Support\Collection<int, Role> */
    protected function editableRoles()
    {
        return Role::query()
            ->where('guard_name', 'web')
            ->whereNotIn('name', array_keys(self::LOCKED))
            ->orderBy('name')
            ->get();
    }

    protected function permissionOptions(): array
    {
        return Permission::query()->where('guard_name', 'web')->orderBy('name')->pluck('name', 'name')->all();
    }

    public function mount(): void
    {
        $this->requireSuperAdmin();

        $state = [];
        foreach ($this->editableRoles() as $role) {
            $state[$role->name] = $role->permissions->pluck('name')->all();
        }

        $this->form->fill(['roles' => $state]);
    }

    public function form(Form $form): Form
    {
        $options = $this->permissionOptions();
        $descriptions = array_intersect_key(self::DESCRIPTIONS, $options);

        $sections = [];
        foreach ($this->editableRoles() as $role) {
            $people = $role->users()->count();

            $sections[] = Forms\Components\Section::make(str($role->name)->replace('_', ' ')->title()->toString())
                ->description($people.' '.str('person')->plural($people).' hold this role.')
                ->collapsible()
                ->schema([
                    Forms\Components\CheckboxList::make('roles.'.$role->name)
                        ->hiddenLabel()
                        ->options($options)
                        ->descriptions($descriptions)
                        ->columns(2)
                        ->bulkToggleable(),
                ]);
        }

        return $form->schema([
            Forms\Components\Placeholder::make('intro')->hiddenLabel()->content(
                'Tick what each role may do, then save. Changes apply the next time each person loads a page. '
                .'Set coordinators approve sign-ups through their set appointments (Sets), not through this list.'
            ),
            ...$sections,
            Forms\Components\Placeholder::make('locked')->hiddenLabel()->content(
                'Not editable here: '.collect(self::LOCKED)->map(fn ($why, $name) => "{$name} ({$why})")->implode(' ')
            ),
        ])->statePath('data');
    }

    public function save(): void
    {
        $this->requireSuperAdmin();

        $state = $this->form->getState()['roles'] ?? [];
        $valid = $this->permissionOptions();
        $changes = [];

        foreach ($this->editableRoles() as $role) {
            // Only real permissions can be granted, whatever the browser sent.
            $wanted = collect($state[$role->name] ?? [])->filter(fn ($p) => isset($valid[$p]))->unique()->values();
            $before = $role->permissions->pluck('name');

            $added = $wanted->diff($before)->values()->all();
            $removed = $before->diff($wanted)->values()->all();

            if ($added === [] && $removed === []) {
                continue;
            }

            $role->syncPermissions($wanted->all());
            $changes[$role->name] = ['added' => $added, 'removed' => $removed];
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        if ($changes !== []) {
            activity('roles')
                ->causedBy(Auth::user())
                ->event('permissions.changed')
                ->withProperties(['changes' => $changes])
                ->log('Role permissions changed: '.implode(', ', array_keys($changes)));
        }

        Notification::make()
            ->title($changes === [] ? 'Nothing changed.' : 'Saved: '.implode(', ', array_keys($changes)).'.')
            ->success()
            ->send();

        $this->mount();
    }
}
