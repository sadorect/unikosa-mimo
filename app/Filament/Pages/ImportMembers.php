<?php

namespace App\Filament\Pages;

use App\Filament\Concerns\SuperAdminOnlyPage;
use App\Models\Chapter;
use App\Models\Set;
use App\Models\User;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Grid;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use PhpOffice\PhpSpreadsheet\IOFactory;

/**
 * Bulk-add members from a CSV or Excel sheet: upload, check the columns were
 * matched, review the rows, import. Rows with a problem are skipped and listed;
 * the rest are created approved and unclaimed (the member claims the profile).
 *
 * The uploaded file is read from its temporary location and never stored.
 */
class ImportMembers extends Page implements HasForms
{
    use InteractsWithForms;
    use SuperAdminOnlyPage;

    protected static ?string $navigationIcon = 'heroicon-o-arrow-up-tray';
    protected static ?string $navigationGroup = 'Management';
    protected static ?int $navigationSort = 5;
    protected static ?string $title = 'Import Members';
    protected static string $view = 'filament.pages.import-members';

    /** field => label, in the order they are offered. */
    public const FIELDS = [
        'name' => 'Full Name *',
        'email' => 'Email *',
        'phone' => 'Phone',
        'graduating_set' => 'Graduating Set',
        'chapter' => 'Chapter/Country',
        'profession' => 'Profession',
        'country' => 'Country',
        'city' => 'City',
        'house' => 'House',
        'bio' => 'Bio',
        'gender' => 'Gender',
        'date_of_birth' => 'Date of Birth',
    ];

    /** Header words that identify each field when the sheet is first read. */
    private const GUESSES = [
        'name' => ['full name', 'name', 'fullname', 'member name'],
        'email' => ['email', 'email address', 'e-mail'],
        'phone' => ['phone', 'phone number', 'mobile', 'telephone', 'whatsapp'],
        'graduating_set' => ['graduating set', 'set', 'graduation set', 'year of graduation', 'set of'],
        'chapter' => ['chapter', 'chapter/country'],
        'profession' => ['profession', 'occupation', 'job'],
        'country' => ['country'],
        'city' => ['city', 'town'],
        'house' => ['house'],
        'bio' => ['bio', 'about'],
        'gender' => ['gender', 'sex'],
        'date_of_birth' => ['date of birth', 'dob', 'birthday', 'birth date'],
    ];

    public ?array $data = [];
    /** Column titles, by position. */
    public array $headers = [];
    public array $rows = [];
    public int $totalRows = 0;
    public int $validRows = 0;
    public int $skippedRows = 0;
    /** Problems per row index. */
    public array $errors = [];
    public bool $showPreview = false;
    public bool $importComplete = false;
    public int $importedCount = 0;

    public function mount(): void
    {
        $this->requireSuperAdmin();
        $this->form->fill(['hasHeader' => true, 'mapping' => []]);
    }

    public function form(Form $form): Form
    {
        $options = fn () => $this->headers;

        return $form
            ->schema([
                Section::make('Upload CSV / Excel file')->schema([
                    FileUpload::make('file')
                        ->label('File')
                        ->acceptedFileTypes(['text/csv', 'text/plain', 'application/csv', 'application/vnd.ms-excel', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])
                        ->maxSize(10240)
                        ->storeFiles(false)
                        ->live()
                        ->afterStateUpdated(fn ($state) => $this->readUpload($state)),
                    Toggle::make('hasHeader')
                        ->label('First row is a header')
                        ->default(true)
                        ->live()
                        ->afterStateUpdated(fn () => $this->readUpload($this->data['file'] ?? null)),
                ]),

                Section::make('Column mapping')
                    ->description('Check each column was matched to the right field. Name and Email are required.')
                    ->schema([
                        Grid::make(3)->schema(array_map(
                            fn (string $field, string $label) => Select::make("mapping.{$field}")
                                ->label($label)
                                ->options($options)
                                ->placeholder('— not in the file —')
                                ->live()
                                ->afterStateUpdated(fn () => $this->validateRows()),
                            array_keys(self::FIELDS),
                            array_values(self::FIELDS),
                        )),
                    ])
                    ->visible(fn () => $this->headers !== []),
            ])
            ->statePath('data');
    }

    /** Column position chosen for a field, or null. */
    protected function column(string $field): ?int
    {
        $value = $this->data['mapping'][$field] ?? null;

        return ($value === null || $value === '') ? null : (int) $value;
    }

    public function readUpload($state): void
    {
        $this->requireSuperAdmin();

        $this->headers = $this->rows = $this->errors = [];
        $this->totalRows = $this->validRows = $this->skippedRows = 0;
        $this->showPreview = false;

        $file = is_array($state) ? Arr::first($state) : $state;
        if (! $file instanceof TemporaryUploadedFile) {
            return;
        }

        try {
            $table = $this->readTable($file);
        } catch (\Throwable $e) {
            Notification::make()->title('Could not read that file')->body($e->getMessage())->danger()->send();

            return;
        }

        $hasHeader = (bool) ($this->data['hasHeader'] ?? true);
        $titles = $hasHeader && $table !== [] ? array_map(fn ($h) => trim((string) $h), array_shift($table)) : [];

        // Without a header row, columns are simply numbered.
        $width = max([count($titles), ...array_map('count', $table), 0]);
        $this->headers = $titles !== [] ? $titles : array_map(fn ($i) => 'Column '.($i + 1), range(0, max($width, 1) - 1));

        $this->rows = array_values(array_filter(
            array_map(fn (array $row) => array_map(fn ($cell) => trim((string) $cell), $row), $table),
            fn (array $row) => array_filter($row, fn ($cell) => $cell !== '') !== [],
        ));
        $this->totalRows = count($this->rows);

        $this->data['mapping'] = $titles !== [] ? $this->guessMapping($titles) : [];
        $this->validateRows();
        $this->showPreview = $this->totalRows > 0;
    }

    /** @return array<int, array<int, mixed>> */
    protected function readTable(TemporaryUploadedFile $file): array
    {
        $extension = strtolower($file->getClientOriginalExtension());

        if (in_array($extension, ['xlsx', 'xls'], true)) {
            return IOFactory::load($file->getRealPath())->getActiveSheet()->toArray();
        }

        $handle = fopen($file->getRealPath(), 'r');
        $table = [];
        while (($row = fgetcsv($handle)) !== false) {
            $table[] = $row;
        }
        fclose($handle);

        return $table;
    }

    /** @return array<string, int> */
    protected function guessMapping(array $titles): array
    {
        $normalised = array_map(fn ($t) => strtolower(trim($t)), $titles);
        $mapping = [];

        foreach (self::GUESSES as $field => $words) {
            foreach ($words as $word) {
                $at = array_search($word, $normalised, true);
                if ($at !== false && ! in_array($at, $mapping, true)) {
                    $mapping[$field] = $at;
                    break;
                }
            }
        }

        return $mapping;
    }

    protected function cell(array $row, string $field): string
    {
        $at = $this->column($field);

        return $at === null ? '' : trim((string) ($row[$at] ?? ''));
    }

    public function validateRows(): void
    {
        $this->errors = [];
        $this->validRows = $this->skippedRows = 0;

        if ($this->column('email') === null || $this->column('name') === null) {
            // Nothing can be checked until both are matched.
            foreach ($this->rows as $index => $_) {
                $this->errors[$index] = ['Match the Name and Email columns first'];
            }
            $this->skippedRows = count($this->rows);

            return;
        }

        $existing = User::query()->pluck('id', 'email')->mapWithKeys(fn ($id, $email) => [strtolower($email) => true])->all();
        $seen = [];

        foreach ($this->rows as $index => $row) {
            $problems = [];
            $email = strtolower($this->cell($row, 'email'));

            if ($this->cell($row, 'name') === '') {
                $problems[] = 'Name is required';
            }

            if ($email === '') {
                $problems[] = 'Email is required';
            } elseif (Validator::make(['e' => $email], ['e' => 'email'])->fails()) {
                $problems[] = 'Invalid email format';
            } elseif (isset($existing[$email])) {
                $problems[] = 'Email already exists';
            } elseif (isset($seen[$email])) {
                $problems[] = 'Email repeated in this file (row '.($seen[$email] + 1).')';
            } else {
                $seen[$email] = $index;
            }

            $this->errors[$index] = $problems;
            $problems === [] ? $this->validRows++ : $this->skippedRows++;
        }
    }

    /** "Set of 2005", "2005 set" or plain "2005" all find the 2005 set. */
    protected function findSet(string $text): ?Set
    {
        if ($text === '') {
            return null;
        }

        $byName = Set::whereRaw('lower(name) = ?', [mb_strtolower($text)])->first();
        if ($byName) {
            return $byName;
        }

        return preg_match('/\b(19|20)\d{2}\b/', $text, $m) ? Set::where('year', (int) $m[0])->first() : null;
    }

    protected function findChapter(string $text): ?Chapter
    {
        if ($text === '') {
            return null;
        }

        $lower = mb_strtolower($text);

        // An exact chapter name wins, then the country, then a name that contains the text.
        return Chapter::whereRaw('lower(name) = ?', [$lower])->first()
            ?? Chapter::whereRaw('lower(country) = ?', [$lower])->first()
            ?? Chapter::whereRaw('lower(name) like ?', ['%'.$lower.'%'])->first();
    }

    public function importMembers(): void
    {
        $this->requireSuperAdmin();
        // The browser holds these values between clicks, so check again here.
        $this->validateRows();

        $this->importedCount = 0;

        foreach ($this->rows as $index => $row) {
            if (! empty($this->errors[$index])) {
                continue;
            }

            $dob = $this->cell($row, 'date_of_birth');
            try {
                $dob = $dob !== '' ? \Carbon\Carbon::parse($dob)->toDateString() : null;
            } catch (\Throwable) {
                $dob = null;
            }

            User::create([
                'name' => $this->cell($row, 'name'),
                'email' => strtolower($this->cell($row, 'email')),
                'phone' => $this->cell($row, 'phone') ?: null,
                'graduating_set_id' => $this->findSet($this->cell($row, 'graduating_set'))?->id,
                'chapter_id' => $this->findChapter($this->cell($row, 'chapter'))?->id,
                'profession' => $this->cell($row, 'profession') ?: null,
                'country' => $this->cell($row, 'country') ?: null,
                'city' => $this->cell($row, 'city') ?: null,
                'house' => $this->cell($row, 'house') ?: null,
                'bio' => $this->cell($row, 'bio') ?: null,
                'gender' => $this->cell($row, 'gender') ?: null,
                'date_of_birth' => $dob,
                'status' => 'approved',
                'imported' => true,
                'account_claimed' => false,
                'imported_at' => now(),
                'password' => null,
            ]);

            $this->importedCount++;
        }

        activity('members')
            ->causedBy(auth()->user())
            ->event('import.members')
            ->withProperties(['created' => $this->importedCount, 'skipped' => $this->skippedRows])
            ->log("Imported {$this->importedCount} members from a file");

        $this->importComplete = true;

        Notification::make()
            ->title('Import complete')
            ->body("Imported {$this->importedCount} members; {$this->skippedRows} skipped.")
            ->success()
            ->send();
    }

    public function downloadTemplate(): \Symfony\Component\HttpFoundation\StreamedResponse
    {
        $this->requireSuperAdmin();
        $headers = array_map(fn ($l) => trim(str_replace('*', '', $l)), array_values(self::FIELDS));

        return response()->streamDownload(function () use ($headers) {
            $handle = fopen('php://output', 'w');
            fputcsv($handle, $headers);
            fputcsv($handle, ['John Doe', 'john@example.com', '+2348012345678', 'Set of 2005', 'Nigeria', 'Engineer', 'Nigeria', 'Lagos', 'House A', 'Bio text', 'Male', '1987-05-15']);
            fclose($handle);
        }, 'member_import_template.csv', ['Content-Type' => 'text/csv']);
    }
}
