<?php

namespace Cabinet\Filament\Livewire;

use Cabinet\Filament\DTO\FileIdentifier;
use Cabinet\Filament\Exceptions\FolderNotAllowed;
use Cabinet\Filament\Livewire\Finder\SelectionMode;
use Cabinet\Filament\Services\Mutations\MoveFilesToFolder;
use Cabinet\Facades\Cabinet;
use Cabinet\Filament\Livewire\Finder\AcceptableTypeChecker;
use Cabinet\Filament\Livewire\Finder\Actions\CreateFolder;
use Cabinet\Filament\Livewire\Finder\Actions\DeleteBulk;
use Cabinet\Filament\Livewire\Finder\Actions\DeleteFile;
use Cabinet\Filament\Livewire\Finder\Actions\DownloadBulk;
use Cabinet\Filament\Livewire\Finder\Actions\DownloadFile;
use Cabinet\Filament\Livewire\Finder\Actions\PreviewFile;
use Cabinet\Filament\Livewire\Finder\Actions\RefreshFile;
use Cabinet\Filament\Livewire\Finder\Actions\RenameFile;
use Cabinet\Filament\Livewire\Finder\Actions\ShareFile;
use Cabinet\Filament\Livewire\Finder\Actions\UploadFile;
use Cabinet\Filament\Livewire\Finder\Breadcrumb;
use Cabinet\Filament\Livewire\Finder\ContextMenuItem;
use Cabinet\Filament\Livewire\Finder\FileTypeDto;
use Cabinet\Filament\Livewire\Finder\SidebarItemDto;
use Cabinet\File;
use Cabinet\FileType;
use Cabinet\Sources\SpatieMediaSource;
use Cabinet\Types\Other;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Session;
use Livewire\Features\SupportFileUploads\WithFileUploads;
use Cabinet\Filament\Jobs\StoreUploadedFileJob;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use Livewire\Component;
use Illuminate\Support\Str;
use Cabinet\Folder;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/**
 * @property-read Collection<File> $files
 * @property-read Collection<Breadcrumb> $breadcrumbs
 * @property-read Collection<SidebarItemDto> $sidebarItems
 * @property-read SidebarItemDto|null $selectedSidebarItem
 * @property-read Folder|null $folder
 * @property-read Folder|null $initialFolder
 * @property-read AcceptableTypeChecker $acceptableTypeChecker
 * @property-read int $totalFileCount
 */
class Finder extends Component implements HasForms, HasActions
{
    use InteractsWithActions;
    use InteractsWithForms;
    use WithFileUploads;

    /** @var class-string<Finder> The component of the global finder modal that file inputs open. */
    protected static string $modalComponent = Finder::class;

    /**
     * Sets the component of the global finder modal, for example a subclass with access checks.
     * The modal and the select action of every file input use this component.
     *
     * @param  class-string<Finder>  $component
     */
    public static function useModalComponent(string $component): void
    {
        static::$modalComponent = $component;
    }

    /**
     * @return class-string<Finder>
     */
    public static function modalComponent(): string
    {
        return static::$modalComponent;
    }

    #[Locked]
    public bool $modal = true;

    /**
     * Whether to sync folder/selection state to URL query params.
     * Enabled automatically in full-screen (non-modal) mode.
     */
    #[Locked]
    public bool $urlState = false;

    #[Locked]
	public ?string $initialFolderId = null;

    #[Locked]
	public ?string $folderId = null;

    /**
     * @var SidebarItemDto[]
     */
    #[Locked]
    public array $sidebarItems = [];

    /**
     * @var FileTypeDto[]
     */
    #[Locked]
    public array $acceptedTypes = [];

	public ?SelectionMode $selectionMode = null;

	public array $selectedFiles = [];

    #[Session]
    public bool $showSidebar = true;

    #[Session]
    public string $viewMode = 'grid';

    #[Session]
    public string $sortColumn = 'name';

    #[Session]
    public string $sortDirection = 'asc';

    /**
     * When true, files are loaded in batches of 100 with a "Load more" button.
     * When false, all files are shown immediately.
     * Search becomes server-side when lazy loading is enabled.
     */
    #[Locked]
    public bool $lazyLoad = true;

    public int $fileLimit = 100;

    public string $searchQuery = '';

    /**
     * When true, the sidebar shows a directory tree instead of sidebar item shortcuts.
     * Set this at component mount time: @livewire(Finder::class, ['treeSidebar' => true])
     * or by passing it through the `open` event (for modal usage, always false).
     */
    #[Locked]
    public bool $treeSidebar = false;

    /**
     * When true and no sidebar items are explicitly provided, the sidebar will
     * automatically be populated with all root-level (parentless) directories.
     */
    #[Locked]
    public bool $autoSidebar = false;

	public array $uploadedFiles = [];

    /**
     * Files left to send in the drop currently being uploaded, announced by
     * the browser before every chunk. The chunk that announces 0 reports the
     * finished drop to the user.
     */
    public int $uploadFilesRemaining = 0;

    /**
     * Files stored so far for the drop currently being uploaded, counted across
     * its chunks so the success notification can name the whole drop.
     */
    public int $uploadedFilesInBatch = 0;

    /**
     * Folder the current drop is going into, null for the folder the finder
     * was showing when the drop happened.
     */
    public ?string $uploadTargetFolderId = null;

    /**
     * Drop currently being uploaded, announced by the browser so a cancelled
     * drop can be recognised by the queued storage jobs.
     */
    public ?string $uploadBatchId = null;

    /**
     * Maximum number of files sent in a single upload request.
     *
     * PHP silently drops every file beyond `max_file_uploads` from a multipart
     * request and prints a startup warning into the response body, which makes
     * the JSON response (and with it the whole upload) unreadable for Livewire.
     * A drop is therefore split into chunks of this size.
     */
    #[Computed]
    public function uploadChunkSize(): int
    {
        $maxFileUploads = (int) ini_get('max_file_uploads');

        return min($maxFileUploads > 0 ? $maxFileUploads : 20, 20);
    }

    /**
     * Folder a drop is stored in, falling back to the open folder when the
     * announced target does not exist (any more).
     */
    protected function uploadFolder(?string $folderId = null): ?Folder
    {
        $target = filled($folderId) ? Cabinet::folder($folderId) : null;

        return $target ?? $this->folder;
    }

    /**
     * Store the chunk that just arrived, then clean up its temporary files.
     */
    public function updatedUploadedFiles(): void
    {
        $folder = $this->uploadFolder($this->uploadTargetFolderId);
        $source = Cabinet::getSource(SpatieMediaSource::TYPE);

        $files = collect($this->uploadedFiles)
            ->filter(fn (?TemporaryUploadedFile $file) => $file?->exists());

        // Livewire appends the next chunk to this list. Empty it, so that the next
        // chunk does not bring back the files of this one.
        $this->uploadedFiles = [];

        if ($files->isEmpty()) {
            Notification::make()
                ->danger()
                ->title(__('cabinet::messages.no-files-uploaded'))
                ->send();

            return;
        }

        $invalidFiles = $files
            ->filter(function (TemporaryUploadedFile $file) {
                $type = Cabinet::determineFileTypeFromMime($file->getMimeType());

                return $this->globalAcceptableTypeChecker->isAccepted($type) === false;
            });

        $validFiles = $files->diff($invalidFiles);

        if ($invalidFiles->isNotEmpty()) {
            $names = $invalidFiles
                ->map(fn (TemporaryUploadedFile $file) => $file->getClientOriginalName());

            if ($names->count() > 3) {
                $names = $names->take(3)->push('...');
            }

            Notification::make()
                ->warning()
                ->title(trans_choice('cabinet::messages.invalid-file-types', $invalidFiles->count()))
                ->body($names->join(', '))
                ->send();

            $invalidFiles->each->delete();
        }

        // Storage happens in the background: uploading into a bucket can take
        // longer than the request timeout, and while such a request runs the
        // finder cannot do anything else (and cancelling would not stop it).
        $disk = FileUploadConfiguration::disk();

        $validFiles->each(function (TemporaryUploadedFile $file) use ($disk, $source, $folder) {
            $queuedPath = 'livewire-upload-queue/' . str()->uuid();

            Storage::disk($disk)->put($queuedPath, $file->readStream());

            StoreUploadedFileJob::dispatch(
                disk: $disk,
                path: $queuedPath,
                name: $file->getClientOriginalName(),
                mimeType: $file->getMimeType(),
                sourceName: $source::TYPE,
                folderId: $folder?->id,
                batchId: $this->uploadBatchId,
            );

            $file->delete();
        });

        $this->uploadedFilesInBatch += $validFiles->count();

        // A drop that exceeds the chunk size arrives in several requests; only
        // the last one (nothing left to send) reports the finished drop.
        if ($this->uploadFilesRemaining <= 0) {
            $skippedFilesText = $invalidFiles->count() > 0
                ? trans_choice('cabinet::messages.files-skipped', $invalidFiles->count())
                : null;

            Notification::make()
                ->success()
                ->title(trans_choice('cabinet::messages.files-uploaded-successfully', $this->uploadedFilesInBatch))
                ->body($skippedFilesText)
                ->send();

            $this->uploadedFilesInBatch = 0;
        }

        if ($folder !== null) {
            $this->dispatch('cabinet:files-uploaded', folderId: $folder->id);
        }

        $this->refresh();
    }

    /**
     * Returns the direct child folders of a given folder for the tree sidebar.
     * Called via $wire.call('getSubfolders', folderId) from Alpine.
     *
     * @return array<array{id: string, name: string, source: string}>
     */
    public function getSubfolders(string $folderId): array
    {
        $folder = Cabinet::folder($folderId);

        if ($folder === null) {
            return [];
        }

        return $folder->files()
            ->filter(fn ($item) => $item instanceof Folder)
            ->sortBy(fn (Folder $f) => mb_strtolower($f->name))
            ->map(fn (Folder $f) => [
                'id'     => $f->id,
                'name'   => $f->name,
                'source' => $f->source ?? '',
            ])
            ->values()
            ->all();
    }

    #[On('open')]
    public function open(
        string $folderId,
        ?array $mode = null,
        array $sidebarItems = [],
        array $selectedFiles = [],
        array $acceptedTypes = [],
    )
    {
        $folder = Cabinet::folder($folderId);

        abort_if($folder === null, 404);

        $this->initialFolderId = $folderId;
        $this->folderId = $folderId;
        $this->fileLimit = 100;
        $this->searchQuery = '';

        $this->sidebarItems = collect($sidebarItems)
            ->map(fn (array $item) => SidebarItemDto::fromLivewire($item))
            ->all();

        $this->acceptedTypes = collect($acceptedTypes)
            ->map(fn (array $type) => FileTypeDto::fromLivewire($type))
            ->filter()
            ->all();

        if ($mode !== null) {
            $this->selectionMode = SelectionMode::fromLivewire($mode);
        }

        $this->selectedFiles = $selectedFiles;
    }

	public function closeFinder()
	{
        $this->initialFolderId = null;
		$this->folderId = null;
        $this->sidebarItems = [];
        $this->acceptedTypes = [];

		$this->selectionMode = null;
        $this->selectedFiles = [];

        $this->dispatch('cabinet:finder-closed');
    }

    public function mount(): void
    {
        // URL state is only meaningful in full-screen (non-modal) mode
        if (!$this->modal) {
            $this->urlState = true;

            // Restore folder from URL if not already set
            if ($this->folderId === null) {
                $urlFolderId = request()->query('folder');
                if ($urlFolderId && Cabinet::folder($urlFolderId)) {
                    $this->folderId = $urlFolderId;
                    $this->initialFolderId = $urlFolderId;
                }
            }

            // Restore selection from URL
            $urlSelected = request()->query('selected');
            if ($urlSelected) {
                $this->selectedFiles = $this->parseUrlSelection($urlSelected);
            }
        }

        // Most pages only pass the folder they open, which then is the root.
        $this->initialFolderId ??= $this->folderId;
    }

    /**
     * Serialize bulk selection array to a URL-safe string.
     * Format: "source:id,source:id"
     */
    protected function serializeUrlSelection(): ?string
    {
        if (empty($this->selectedFiles)) {
            return null;
        }

        return collect($this->selectedFiles)
            ->map(fn (array $file) => "{$file['source']}:{$file['id']}")
            ->join(',');
    }

    /**
     * Parse a URL selection string back into file identifier arrays.
     */
    protected function parseUrlSelection(string $value): array
    {
        return collect(explode(',', $value))
            ->map(function (string $pair) {
                $parts = explode(':', $pair, 2);
                if (count($parts) !== 2) {
                    return null;
                }

                $file = Cabinet::file($parts[0], $parts[1]);
                if ($file === null) {
                    return null;
                }

                return $file->toIdentifier();
            })
            ->filter()
            ->values()
            ->all();
    }

    /**
     * Push current folder/selection state to the browser URL.
     * Only dispatches in full-screen mode.
     */
    protected function syncUrlState(): void
    {
        if (!$this->urlState) {
            return;
        }

        // Named arguments: the browser reads them as `$event.detail.folder` and `$event.detail.selected`.
        $this->dispatch(
            'cabinet:url-state-changed',
            folder: $this->folderId,
            selected: $this->serializeUrlSelection(),
        );
    }

    public function loadMore(): void
    {
        if (!$this->lazyLoad) {
            return;
        }

        $this->fileLimit += 100;
        $this->refresh();
    }

    public function updatedSearchQuery(): void
    {
        if (!$this->lazyLoad) {
            return;
        }

        $this->fileLimit = 100;
        $this->refresh();
    }

    public function clearSelection(): void
    {
        $this->selectedFiles = [];
        $this->syncUrlState();
    }

    /**
     * The browser tells us it cancelled a drop: mark it so the storage jobs
     * that are still queued for it skip their file.
     */
    public function abandonUploads(?string $batchId = null): void
    {
        if (filled($batchId)) {
            Cache::put(StoreUploadedFileJob::cancelledKey($batchId), true, now()->addHours(2));
        }
    }

    public function refresh()
    {
        unset($this->folder);
        unset($this->files);
        unset($this->breadcrumbs);
    }

    #[On('deselectFile')]
    public function deselectFile(string $source, string $id): void
    {
        $this->selectedFiles = collect($this->selectedFiles)
            ->filter(fn (array $file) => $file['source'] !== $source || $file['id'] !== $id)
            ->values()
            ->all();
    }

    public function confirmFileSelection()
    {
        if (!$this->selectionMode) {
            return;
        }

        $files = collect($this->selectedFiles)
            ->map(fn (array $file) => Cabinet::file($file['source'], $file['id']))
            ->filter() // Remove null values (files not found)
            ->filter(fn (File $file) => $this->acceptableTypeChecker->isAccepted($file->type))
            //->filter(/** TODO: fine-grained auth check */)
            ->map(fn (File $file) => $file->toIdentifier());

        $livewireId = str($this->selectionMode->livewireId)
            ->lower();

        $this->dispatch(
            "cabinet:file-input:{$livewireId}:confirm",
            statePath: $this->selectionMode->statePath,
            files: $files->all(),
        );

		$this->dispatch(
            "cabinet:file-input:confirm",
			livewireId: $livewireId,
            statePath: $this->selectionMode->statePath,
            files: $files->all(),
        );

        $this->closeFinder();
    }

    public function toggleSort(string $column)
    {
        if ($this->sortColumn === $column) {
            $this->sortDirection = $this->sortDirection === 'asc' ? 'desc' : 'asc';
        } else {
            $this->sortColumn = $column;
            $this->sortDirection = 'asc';
        }

        $this->refresh();
    }

    public function openFolder(string $id)
    {
        // only allow setting if the folder id is found in the current folder
        // or sidebar items

        if ($this->folder?->id === $id) {
            return;
        }

        $this->folderId = $id;

        // Keep selection across folders in selection mode; reset in browse mode
        if ($this->selectionMode === null) {
            $this->selectedFiles = [];
        }

        $this->fileLimit = 100;
        $this->searchQuery = '';

        $this->refresh();
        $this->dispatch('cabinet:folder-opened');
        $this->syncUrlState();
    }

    /**
     * Move files of the open folder into another folder.
     *
     * @param  array<int, mixed>  $files  File identifiers from the browser.
     */
    public function moveFiles(array $files, ?string $folderId, MoveFilesToFolder $moveFilesToFolder): void
    {
        if ($this->folder === null || $folderId === null) {
            return;
        }

        try {
            $movedFiles = $moveFilesToFolder->run(
                sourceFolder: $this->folder,
                targetFolderId: $folderId,
                fileIdentifiers: collect($files)
                    ->map(fn (mixed $file): ?FileIdentifier => FileIdentifier::tryFromBrowser($file))
                    ->filter()
                    ->all(),
                allowedFolderIds: $this->getAllowedFolderIds(),
            );
        } catch (FolderNotAllowed) {
            Notification::make()
                ->danger()
                ->title(__('cabinet::messages.unknown-error'))
                ->send();

            return;
        }

        // The selection only spans folders while files are being picked.
        if ($this->selectionMode === null) {
            foreach ($movedFiles as $file) {
                $this->deselectFile($file->source, $file->id);
            }

            $this->syncUrlState();
        }

        $this->refresh();
    }

    /**
     * The root folder and the sidebar items. Sidebar items can lie outside of
     * the root: a deal also links the folders of its estates.
     *
     * @return string[]
     */
    protected function getAllowedFolderIds(): array
    {
        return collect($this->sidebarItems)
            ->map(fn (SidebarItemDto $item): string => $item->id)
            ->push($this->initialFolderId)
            ->filter()
            ->values()
            ->all();
    }

    #[Computed]
    public function initialFolder(): ?Folder
    {
        return $this->initialFolderId
            ? Cabinet::folder($this->initialFolderId)
            : null;
    }

    #[Computed]
    public function folder(): ?Folder
    {
        return $this->folderId
            ? Cabinet::folder($this->folderId)
            : null;
    }

    #[Computed]
    public function selectedSidebarItem(): ?SidebarItemDto
    {
        $breadcrumbs = $this->breadcrumbs->reverse();

        $selectedItem = null;
        $closeness = null;

        // Go through the breadcrumbs and find item that's the closest to the current folder
        // or the current folder itself
        foreach ($this->sidebarItems as $item) {
            $folderId = $item->id;

            if ($folderId === null) {
                continue;
            }

            // If the folder is the current folder, return it immediately
            if ($folderId === $this->folderId) {
                return $item;
            }

            // Find the closest sidebar item to the current folder
            foreach ($breadcrumbs as $index => $breadcrumb) {
                // If the item's folder is in the breadcrumbs and it's closer than the current closest item,
                // set it as the closest item
                if ($breadcrumb->folderId === $folderId && ($closeness === null || $index < $closeness)) {
                    $closeness = $index;
                    $selectedItem = $item;

                    // We don't need to check the rest of the breadcrumbs
                    break;
                }
            }
        }

        return $selectedItem;
    }

    /**
     * @return Collection<File>
     */
    #[Computed]
    public function files(): Collection
    {
        return $this->allFiles()->take($this->lazyLoad ? $this->fileLimit : null);
    }

    /**
     * Total file count in the current folder (after search/sort, before limit).
     */
    #[Computed]
    public function totalFileCount(): int
    {
        return $this->allFiles()->count();
    }

    /**
     * All files in the current folder, filtered and sorted but not limited.
     *
     * @return Collection<File>
     */
    protected function allFiles(): Collection
    {
        $files = $this->folder?->files() ?? collect();

        // Server-side search filter (lazy load mode only)
        if ($this->lazyLoad && filled($this->searchQuery)) {
            $query = Str::lower($this->searchQuery);
            $files = $files->filter(fn ($fileOrFolder) =>
                Str::contains(Str::lower($fileOrFolder->name), $query)
            );
        }

        return $files
            ->sortBy(function ($fileOrFolder) {
                $isFolder = $fileOrFolder instanceof Folder;
                $folderPrefix = $isFolder ? 0 : 1;

                if ($isFolder) {
                    return [$folderPrefix, Str::lower($fileOrFolder->name)];
                }

                $value = match ($this->sortColumn) {
                    'name' => Str::lower($fileOrFolder->name),
                    'type' => Str::lower($fileOrFolder->type->name()),
                    'size' => $fileOrFolder->size,
                    'created' => $fileOrFolder->createdAt?->getTimestamp() ?? 0,
                    default => Str::lower($fileOrFolder->name),
                };

                return [$folderPrefix, $value];
            }, SORT_REGULAR, $this->sortDirection === 'desc');
    }

    #[Computed]
    public function breadcrumbs(): Collection
    {
        $directory = $this->folder?->findDirectoryOrFail();

        if ($directory === null) {
            return collect();
        }

        $breadcrumbs = collect([
            new Breadcrumb(
                folderId: $directory->id,
                label: $directory->asFolder()->name,
            )
        ]);

        $directory = $directory->parentDirectory;

        while ($directory !== null) {
            $breadcrumbs->push(new Breadcrumb(
                folderId: $directory->id,
                label: $directory->asFolder()->name,
            ));

            $directory = $directory->parentDirectory;
        }

        return $breadcrumbs->reverse();
    }

    public function createFolderAction(): Action
    {
        return CreateFolder::make('createFolder')
            ->parentFolder($this->folder);
    }

    public function uploadFileAction(): Action
    {
        return UploadFile::make('uploadFile')
            ->parentFolder($this->folder)
            ->uploadForm($this->selectedSidebarItem?->uploadForm);
    }

    public function selectFileAction(): Action
    {
        return Action::make('selectFile')
            ->icon('heroicon-o-check-circle')
            ->action(fn () => $this->confirmSelection());
    }

    public function renameAction(): Action
    {
        return RenameFile::make('rename');
    }

    public function deleteAction(): Action
    {
        return DeleteFile::make('delete');
    }

    public function downloadFileAction(): Action
    {
        return DownloadFile::make('downloadFile');
    }

    public function shareFileAction(): Action
    {
        return ShareFile::make('shareFile');
    }

    public function previewFileAction(): Action
    {
        return PreviewFile::make('previewFile');
    }

    public function refreshFileAction(): Action
    {
        return RefreshFile::make('refreshFile');
    }

    public function deleteBulkAction(): Action
    {
        return DeleteBulk::make('deleteBulk');
    }

    public function downloadBulkAction(): Action
    {
        return DownloadBulk::make('downloadBulk');
    }

    public function deselectAllAction(): Action
    {
        return Action::make('deselectAll')
            ->label(__('cabinet::actions.deselect-all'))
            ->icon('heroicon-o-x-mark')
            ->color('gray')
            ->action(fn () => $this->clearSelection());
    }

    public function deselectAction(): Action
    {
        return Action::make('deselect')
            ->label(__('cabinet::actions.deselect'))
            ->icon('heroicon-o-x-mark')
            ->color('gray')
            ->action(function (array $arguments) {
                $this->deselectFile($arguments['source'], $arguments['id']);
                $this->syncUrlState();
            });
    }

    /**
     * Load file references for the detail panel.
     *
     * Cabinet resolves its own filerefs. Host applications can listen to the
     * `cabinet:file-references-loaded` browser event and inject additional
     * references by dispatching `cabinet:extra-references` with their data,
     * OR they can override this method by extending the Finder component.
     *
     * @return array<array{label: string, url: string|null, icon: string|null, typeLabel: string|null, thumbnailUrl: string|null}>
     */
    public function loadFileReferences(string $source, string $id): array
    {
        $file = Cabinet::file($source, $id);

        if ($file === null) {
            return [];
        }

        return collect(Cabinet::resolveFileReferences($file))
            ->map(function (array $reference): array {
                // The panel renders client-side, so icon names have to arrive
                // as markup (same as the context menu items).
                $reference['iconHtml'] = $reference['icon'] === null
                    ? null
                    : svg($reference['icon'], 'w-4 h-4')->toHtml();

                return $reference;
            })
            ->all();
    }

    public function moveFileInSelection(int $from, int $to)
    {
        // As PHP:
        $file = $this->selectedFiles[$from];

        $filesWithoutMovedFile = collect($this->selectedFiles)
            ->filter(fn ($file, $index) => $index !== $from)
            ->values();

        $filesWithoutMovedFile->splice($to, 0, [$file]);

        $this->selectedFiles = $filesWithoutMovedFile->all();

        $this->skipRender();
    }

    /**
     * @return Action[]
     */
    public function getToolbarActions(): array
    {
        return [
            $this->uploadFileAction,
            $this->createFolderAction
        ];
    }

    /**
     * Files a bulk action operates on.
     *
     * The context menu only knows the file it was opened on, so it mounts the
     * action with that single identifier as arguments. Bulk actions ("Delete
     * all", "Download all") act on the current selection instead, unless the
     * caller passed an explicit `files` list.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<int, array{source: string, id: string}>
     */
    public function bulkActionFiles(array $arguments): array
    {
        return $arguments['files'] ?? $this->selectedFiles;
    }

    #[Computed]
    public function contextMenus(): Collection
    {
        $menus = $this->files
            ->unique('type')
            ->mapWithKeys(fn (File|Folder $file) => [
                $file->type->slug() => match ($file->type::class) {
                    \Cabinet\Types\Folder::class => [
                        ContextMenuItem::fromAction($this->renameAction),
                        ContextMenuItem::fromAction($this->deleteAction)
                    ],
                    default => [
                        ContextMenuItem::fromAction($this->previewFileAction),
                        ContextMenuItem::fromAction($this->renameAction),
                        ContextMenuItem::fromAction($this->downloadFileAction),
                        ContextMenuItem::fromAction($this->shareFileAction),
                        ContextMenuItem::fromAction($this->refreshFileAction),
                        ContextMenuItem::fromAction($this->deleteAction)
                    ]
                }
            ])
            ->mapWithKeys(fn (array $items, string $type) => [
                $type => collect($items)
                    ->map(fn (Arrayable $item) => $item->toArray())
                    ->toArray()
            ]);

        // Add bulk context menu when files are selected in browse mode
        if (!$this->selectionMode && !empty($this->selectedFiles)) {
            $menus['bulk'] = [
                ContextMenuItem::fromAction($this->deselectAction)->toArray(),
                [
                    'label' => '',
                    'seperator' => true,
                ],
                ContextMenuItem::fromAction($this->downloadBulkAction)->toArray(),
                ContextMenuItem::fromAction($this->deleteBulkAction)->toArray(),
                ContextMenuItem::fromAction($this->deselectAllAction)->toArray(),
            ];
        }

        return $menus;
    }

    #[Computed]
    public function acceptableTypeChecker(): AcceptableTypeChecker
    {
        return new AcceptableTypeChecker(
            acceptableTypes: collect($this->acceptedTypes)
                ->map(fn (FileTypeDto $type) => $type->toFileType())
        );
    }

    #[Computed]
    public function globalAcceptableTypeChecker(): AcceptableTypeChecker
    {
        $types = Cabinet::validFileTypes()
            ->filter(fn (FileType $type) => !($type instanceof Other));

        return new AcceptableTypeChecker($types);
    }

    /**
     * Map internal source names to public URL-friendly slugs.
     * This keeps implementation details (like "spatie-media") out of URLs.
     */
    protected function publicSourceSlug(string $source): string
    {
        return match ($source) {
            'spatie-media' => 'media',
            default => $source,
        };
    }

    /**
     * Render extra entries before the files of the current folder, for
     * example placeholders for files that are still being created.
     *
     * Override this in a subclass. Return `<li>` cards for the grid view
     * and `<tr>` rows for the list view, or null to render nothing.
     *
     * @param string $viewMode 'grid' or 'list'
     */
    public function renderLeadingEntries(string $viewMode): ?Htmlable
    {
        return null;
    }

    /**
     * Generate a stable signed thumbnail URL for a specific file.
     * Returns null if the cabinet.files.thumbnail route is not registered.
     *
     * @param string $variant 'normal' or 'tiny'
     */
    public function stableThumbnailUrl(string $source, string $id, ?string $variant = null): ?string
    {
        if (!app('router')->has('cabinet.files.thumbnail')) {
            return null;
        }

        $url = route('cabinet.files.thumbnail', [
            'source' => $this->publicSourceSlug($source),
            'id' => $id,
        ]);

        if ($variant !== null) {
            $url .= '?variant=' . $variant;
        }

        return \Cabinet\RollingSignature\Signature::url($url)->signedUrl();
    }

    /**
     * Generate a stable signed original file URL for a specific file.
     * Returns null if the cabinet.files.original route is not registered.
     */
    public function stableFileUrl(string $source, string $id): ?string
    {
        if (!app('router')->has('cabinet.files.original')) {
            return null;
        }

        return \Cabinet\RollingSignature\Signature::route('cabinet.files.original', [
            'source' => $this->publicSourceSlug($source),
            'id' => $id,
        ])->signedUrl();
    }

    /**
     * Generate a stable signed inline preview URL for a specific file.
     * Returns null if the cabinet.files.preview route is not registered.
     */
    public function stablePreviewUrl(string $source, string $id): ?string
    {
        if (!app('router')->has('cabinet.files.preview')) {
            return null;
        }

        return \Cabinet\RollingSignature\Signature::route('cabinet.files.preview', [
            'source' => $this->publicSourceSlug($source),
            'id' => $id,
        ])->signedUrl();
    }

	public function render()
    {
        // Auto-populate sidebar with root-level directories when enabled
        // and no explicit sidebar items have been provided.
        if ($this->autoSidebar && empty($this->sidebarItems)) {
            $directoryClass = config('cabinet.directory_model', \Cabinet\Models\Directory::class);

            $this->sidebarItems = $directoryClass::whereNull('parent_directory_id')
                ->get()
                ->map(fn ($directory) => new SidebarItemDto(
                    id: $directory->id,
                    label: $directory->translation_key
                        ? trans_choice($directory->translation_key, 9999)
                        : $directory->name,
                    icon: 'heroicon-o-folder',
                ))
                ->all();
        }

        $view = $this->modal
            ? 'cabinet-filament::livewire.finder-modal'
            : 'cabinet-filament::livewire.finder-page';

        $thumbnailUrls = [];
        $fileUrls = [];
        $previewUrls = [];

        foreach ($this->files as $fileOrFolder) {
            if ($fileOrFolder instanceof File) {
                $key = $fileOrFolder->source . ':' . $fileOrFolder->id;
                $thumbnailUrls[$key] = [
                    'normal' => $this->stableThumbnailUrl($fileOrFolder->source, $fileOrFolder->id, 'normal'),
                    'tiny' => $this->stableThumbnailUrl($fileOrFolder->source, $fileOrFolder->id, 'tiny'),
                ];
                $fileUrls[$key] = $this->stableFileUrl($fileOrFolder->source, $fileOrFolder->id);
                $previewUrls[$key] = $this->stablePreviewUrl($fileOrFolder->source, $fileOrFolder->id);
            }
        }

        $data = [
            'folder' => $this->folder,
            'acceptedTypeChecker' => $this->acceptableTypeChecker,
            'breadcrumbs' => $this->breadcrumbs,
            'files' => $this->files,
            'toolbarActions' => $this->getToolbarActions(),
            'contextMenus' => $this->contextMenus,
            'selectionMode' => $this->selectionMode,
            'sidebarItems' => collect($this->sidebarItems),
            'selectedSidebarItem' => $this->selectedSidebarItem,
            'thumbnailUrls' => $thumbnailUrls,
            'fileUrls' => $fileUrls,
            'previewUrls' => $previewUrls,
            'selectedFiles' => $this->selectedFiles,
            'treeSidebar' => $this->treeSidebar,
            'initialFolderId' => $this->initialFolderId,
            'lazyLoad' => $this->lazyLoad,
            'hasMoreFiles' => $this->lazyLoad && $this->totalFileCount > $this->fileLimit,
        ];

        return view($view, $data);
    }
}
