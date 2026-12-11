<?php

namespace App\Filament\Resources;

use App\Filament\Concerns\HasPermissionGuardedResource;
use App\Filament\Resources\BlogPostResource\Pages;
use App\Models\BlogPost;
use Filament\Forms;
use Illuminate\Support\Facades\Storage;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

class BlogPostResource extends Resource
{
    use HasPermissionGuardedResource;

    protected static string|array $permission = ['manage blog', 'moderate content'];

    protected static ?string $model = BlogPost::class;
    protected static ?string $navigationIcon = 'heroicon-o-pencil-square';
    protected static ?string $navigationGroup = 'Content';
    protected static ?int $navigationSort = 12;

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\TextInput::make('title')->required(),
            Forms\Components\Textarea::make('excerpt'),
            Forms\Components\RichEditor::make('body')
                ->required()
                ->columnSpanFull()
                ->helperText('Use the paperclip to add as many pictures as you like, anywhere in the post. JPG, PNG, WebP or GIF, up to 5 MB each.')
                ->fileAttachmentsDisk(config('filesystems.media_disk'))
                ->fileAttachmentsDirectory('blog/inline')
                ->fileAttachmentsVisibility('public')
                // Filament 3.3 cannot restrict attachment types, and the public disk is served
                // by a web server that runs .php files, so accept real images only.
                ->saveUploadedFileAttachmentsUsing(function ($component, $file) {
                    $mime = (string) $file->getMimeType();
                    if (! in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true) || $file->getSize() > 5 * 1024 * 1024) {
                        throw \Illuminate\Validation\ValidationException::withMessages([
                            'data.body' => 'Only JPG, PNG, WebP or GIF pictures up to 5 MB can be added to a post.',
                        ]);
                    }

                    // store() names the file from its detected type, never the uploaded name.
                    return $file->store($component->getFileAttachmentsDirectory(), $component->getFileAttachmentsDiskName());
                }),
            Forms\Components\FileUpload::make('featured_image')
                ->label('Featured image')
                ->helperText('Shown at the top of the post and in link previews on WhatsApp, Facebook and X. 1200 x 630 px works best. JPG, PNG, WebP or GIF, up to 5 MB.')
                ->image()
                ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp', 'image/gif'])
                ->maxSize(5120)
                ->disk(config('filesystems.media_disk'))
                ->directory('blog')
                ->columnSpanFull()
                // Same convention as event covers: store a ready-to-render absolute URL.
                ->saveUploadedFileUsing(function ($component, $file) {
                    $disk = $component->getDiskName();
                    $path = $file->storeAs($component->getDirectory(), $component->getUploadedFileNameForStorage($file), $disk);

                    return Storage::disk($disk)->url($path);
                })
                ->getUploadedFileUsing(fn ($file) => [
                    'name' => basename((string) $file),
                    'size' => 0,
                    'type' => null,
                    'url' => $file,
                ]),
            Forms\Components\Select::make('status')->options([
                'draft' => 'Draft', 'pending' => 'Pending Review', 'published' => 'Published',
            ])->required(),
            Forms\Components\DateTimePicker::make('published_at'),
            Forms\Components\Select::make('categories')->relationship('categories', 'name')->multiple()->preload(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\ImageColumn::make('featured_image')->label('')->square(),
                Tables\Columns\TextColumn::make('title')->searchable(),
                Tables\Columns\TextColumn::make('author.name')->label('Author'),
                Tables\Columns\TextColumn::make('status')->badge(),
                Tables\Columns\TextColumn::make('published_at')->dateTime(),
            ])
            ->actions([Tables\Actions\EditAction::make(), Tables\Actions\DeleteAction::make()]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListBlogPosts::route('/'),
            'create' => Pages\CreateBlogPost::route('/create'),
            'edit' => Pages\EditBlogPost::route('/{record}/edit'),
        ];
    }
}
