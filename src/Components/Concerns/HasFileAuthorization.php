<?php

namespace Cabinet\Filament\Components\Concerns;

use Cabinet\Facades\Cabinet;
use Cabinet\File;
use Cabinet\Models\FileRef;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Throwable;

/**
 * Decides which files the current user may put into a file input.
 *
 * The state of a file input comes from the browser, so a forged file id can arrive. A file
 * that is already stored on the record stays valid. A new file must pass the rule of the field
 * ({@see authorizeFile()}) or the global rule ({@see authorizeFilesUsing()}). Without a rule,
 * every file passes.
 */
trait HasFileAuthorization
{
    /** @var (Closure(File, self): bool)|null The rule for every file input, set once when the app boots. */
    protected static ?Closure $authorizeFilesUsing = null;

    /** @var Closure|null The rule of this field. It gets `$file` and wins over the global rule. */
    protected ?Closure $authorizeFileUsing = null;

    /**
     * Sets the rule for every file input. Give null to remove it.
     *
     * @param  (Closure(File, self): bool)|null  $callback
     */
    public static function authorizeFilesUsing(?Closure $callback): void
    {
        static::$authorizeFilesUsing = $callback;
    }

    /**
     * Sets the rule of this field. The closure gets `$file` and returns true when the user may use it.
     */
    public function authorizeFile(?Closure $callback): static
    {
        $this->authorizeFileUsing = $callback;

        return $this;
    }

    public function hasFileAuthorization(): bool
    {
        return $this->authorizeFileUsing !== null || static::$authorizeFilesUsing !== null;
    }

    public function mayUseFile(File $file): bool
    {
        if ($this->authorizeFileUsing !== null) {
            return (bool) $this->evaluate($this->authorizeFileUsing, ['file' => $file], [File::class => $file]);
        }

        if (static::$authorizeFilesUsing !== null) {
            return (bool) (static::$authorizeFilesUsing)($file, $this);
        }

        return true;
    }

    /**
     * The files of the given state that are not stored on the record and that the rule refuses.
     * A file id that does not resolve to a file is refused too.
     *
     * @return list<array<string, mixed>>
     */
    public function getRefusedFileIdentifiers(mixed $state): array
    {
        if (! $this->hasFileAuthorization()) {
            return [];
        }

        $stored = $this->getStoredFileKeys();

        return collect(static::normalizeFileIdentifiers($state))
            ->reject(function (array $identifier) use ($stored): bool {
                $key = static::fileKey($identifier);

                if ($key !== null && in_array($key, $stored, true)) {
                    return true;
                }

                $file = static::resolveFile($identifier);

                return $file !== null && $this->mayUseFile($file);
            })
            ->values()
            ->all();
    }

    /**
     * The keys (`source:id`) of the files that the record holds now. The value comes from the
     * database, not from the browser.
     *
     * @return list<string>
     */
    protected function getStoredFileKeys(): array
    {
        $record = $this->getRecord();

        if (! $record instanceof Model || ! $record->exists) {
            return [];
        }

        $relationship = $this->getRelationship();

        if ($relationship !== null && method_exists($record, $relationship)) {
            return $record->{$relationship}()
                ->get()
                ->map(function (mixed $ref): ?string {
                    try {
                        return $ref instanceof FileRef ? static::fileKey($ref->file()->toIdentifier()) : null;
                    } catch (Throwable) {
                        return null;
                    }
                })
                ->filter()
                ->values()
                ->all();
        }

        $name = $this->getName();

        if (! array_key_exists($name, $record->getAttributes())) {
            return [];
        }

        return collect(static::normalizeFileIdentifiers($record->getAttribute($name)))
            ->map(fn (array $identifier): ?string => static::fileKey($identifier))
            ->filter()
            ->values()
            ->all();
    }

    /**
     * One identifier or a list of identifiers as a list.
     *
     * @return list<array<string, mixed>>
     */
    protected static function normalizeFileIdentifiers(mixed $state): array
    {
        if (is_string($state)) {
            $state = json_decode($state, true);
        }

        if (! is_array($state) || $state === []) {
            return [];
        }

        $items = isset($state['source']) || isset($state['id']) ? [$state] : $state;

        return collect($items)
            ->map(fn (mixed $item): array => is_array($item) ? $item : ['invalid' => $item])
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $identifier
     */
    protected static function fileKey(array $identifier): ?string
    {
        $source = $identifier['source'] ?? null;
        $id = $identifier['id'] ?? null;

        return is_string($source) && (is_string($id) || is_int($id)) ? "{$source}:{$id}" : null;
    }

    /**
     * @param  array<string, mixed>  $identifier
     */
    protected static function resolveFile(array $identifier): ?File
    {
        $source = $identifier['source'] ?? null;
        $id = $identifier['id'] ?? null;

        if (! is_string($source) || ! (is_string($id) || is_int($id))) {
            return null;
        }

        try {
            $file = Cabinet::file($source, (string) $id);
        } catch (Throwable) {
            return null;
        }

        return $file instanceof File ? $file : null;
    }

    /**
     * The validation rule that refuses a state with files the user may not use.
     */
    protected function makeFileAuthorizationRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if ($this->getRefusedFileIdentifiers($value) === []) {
                return;
            }

            $fail(trans()->has('cabinet::messages.file-not-authorized')
                ? __('cabinet::messages.file-not-authorized')
                : 'You may not use one of the selected files.');
        };
    }
}
