<?php

namespace Stats4sd\OdkLink\Core\Imports\Workbook;

use Illuminate\Http\UploadedFile;
use Stats4sd\OdkLink\Core\Exceptions\InvalidWorkbookUpload;

/**
 * The workbook file an action is given: where it is on this machine and what its author called it.
 *
 * The original name comes from the browser. It decides nothing but the extension check, and is never used
 * as a path.
 */
final readonly class WorkbookUpload
{
    public function __construct(public string $path, public string $originalName) {}

    public static function fromUploadedFile(UploadedFile $file): self
    {
        return new self((string) $file->getRealPath(), $file->getClientOriginalName());
    }

    /**
     * Refuses a file before anything reads it: missing, not named `.xlsx`, empty or over the size limit.
     *
     * @throws InvalidWorkbookUpload
     */
    public function assertAcceptable(int $maxFileKilobytes): void
    {
        if ($this->path === '' || ! is_file($this->path) || ! is_readable($this->path)) {
            throw InvalidWorkbookUpload::because(InvalidWorkbookUpload::MISSING);
        }

        if (! str_ends_with(strtolower(trim($this->originalName)), '.xlsx')) {
            throw InvalidWorkbookUpload::because(InvalidWorkbookUpload::NOT_XLSX);
        }

        $bytes = (int) filesize($this->path);

        if ($bytes === 0) {
            throw InvalidWorkbookUpload::because(InvalidWorkbookUpload::EMPTY);
        }

        if ($bytes > $maxFileKilobytes * 1024) {
            throw InvalidWorkbookUpload::because(InvalidWorkbookUpload::TOO_LARGE, ['max' => $maxFileKilobytes]);
        }
    }

    /** SHA-256 of the bytes. */
    public function checksum(): string
    {
        return (string) hash_file('sha256', $this->path);
    }
}
