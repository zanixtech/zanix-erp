<?php

namespace App\Exports;

use App\Attachments\AttachmentService;
use App\Jobs\ExportTenantData;
use App\Metadata\FieldType;
use App\Models\DocType;
use App\Models\User;
use App\Notices\Notice;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Number;
use RuntimeException;
use ZipArchive;

/**
 * A customer's full data export (spec §8.3): every kind of record as a CSV
 * (Excel opens them), the users (no passwords or 2FA secrets), and every
 * attached file, in one ZIP kept 7 days. Runs inside the customer's tenant.
 */
class DataExport
{
    public const DISK = 'local';

    public const KEEP_DAYS = 7;

    /** Never exported: secrets. */
    private const SECRET_COLUMNS = ['password', 'remember_token', 'app_authentication_secret', 'app_authentication_recovery_codes', 'approval_pin', 'invite_token', 'smtp_password'];

    public function make(): string
    {
        $this->cleanUp();
        $disk = Storage::disk(self::DISK);
        $disk->makeDirectory('exports');
        $name = 'exports/zanix-export-'.now()->format('Ymd-His').'.zip';
        $zip = new ZipArchive;
        if ($zip->open($disk->path($name), ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('The export file could not be created.');
        }

        $tables = [];
        foreach (DocType::query()->with('fields')->orderBy('module')->orderBy('name')->get() as $docType) {
            if (! Schema::hasTable($docType->table_name) || isset($tables[$docType->table_name])) {
                continue;
            }
            $secret = $docType->fields->where('fieldtype', FieldType::Password)->pluck('fieldname')->all();
            $tables[$docType->table_name] = $this->csv($zip, ($docType->is_child ? 'lines/' : 'records/').$docType->name.'.csv', $docType->table_name, $secret);
        }
        $tables['customer_notes'] = $this->csv($zip, 'records/customer_notes.csv', 'customer_notes', []);
        $tables['users'] = $this->csv($zip, 'users.csv', 'users', []);

        $files = 0;
        foreach (DB::table('attachments')->join('doc_types', 'doc_types.id', '=', 'attachments.doc_type_id')->whereNull('attachments.private_detail_id')->get(['attachments.*', 'doc_types.name as doc_type']) as $file) {
            $attachments = Storage::disk(AttachmentService::DISK);
            if ($attachments->exists($file->path)) {
                $zip->addFile($attachments->path($file->path), "files/{$file->doc_type}/{$file->document_id}/{$file->id}-".basename($file->file_name));
                $files++;
            }
        }
        $zip->addFromString('README.txt', $this->readme($tables, $files));
        $zip->close();

        return $name;
    }

    /** Exports older than 7 days are removed. */
    public function cleanUp(): void
    {
        $disk = Storage::disk(self::DISK);
        foreach ($disk->files('exports') as $file) {
            if ($disk->lastModified($file) < now()->subDays(self::KEEP_DAYS)->getTimestamp()) {
                $disk->delete($file);
            }
        }
    }

    /** Starts an export in the background; the user gets a notification with the download when it is ready. */
    public static function prepare(User $user): Notice
    {
        ExportTenantData::dispatch((string) tenant()->getTenantKey(), $user->id);

        return Notice::success(__('The export is being prepared. You\'ll get a notification with the download when it\'s ready (a few minutes for a big company).'));
    }

    public static function downloadUrl(string $file): string
    {
        return route('zanix.export.download', ['subdomain' => tenant()?->subdomain(), 'file' => $file]);
    }

    /** @return list<array{name: string, size: string, made: string, url: string}> ready exports for the screen, newest first */
    public function listed(): array
    {
        return array_map(fn ($e) => ['name' => $e['name'], 'size' => Number::fileSize($e['size']), 'made' => date('Y-m-d H:i', $e['made']), 'url' => self::downloadUrl($e['name'])], $this->ready());
    }

    /** @return list<array{name: string, size: int, made: int}> ready exports, newest first */
    public function ready(): array
    {
        $disk = Storage::disk(self::DISK);

        return collect($disk->files('exports'))->filter(fn ($f) => str_ends_with($f, '.zip'))
            ->map(fn ($f) => ['name' => basename($f), 'size' => $disk->size($f), 'made' => $disk->lastModified($f)])->sortByDesc('made')->values()->all();
    }

    /** @param list<string> $secret */
    private function csv(ZipArchive $zip, string $path, string $table, array $secret): int
    {
        $columns = array_values(array_diff(Schema::getColumnListing($table), [...self::SECRET_COLUMNS, ...$secret]));
        $stream = fopen('php://temp', 'w+');
        fwrite($stream, "\xEF\xBB\xBF"); // so Excel reads Kurdish and Arabic correctly
        fputcsv($stream, $columns, escape: '');
        $count = 0;
        DB::table($table)->select($columns)->orderBy(in_array('id', $columns, true) ? 'id' : $columns[0])->chunk(1000, function ($rows) use ($stream, &$count) {
            foreach ($rows as $row) {
                fputcsv($stream, array_map(fn ($v) => is_bool($v) ? (int) $v : $v, (array) $row), escape: '');
                $count++;
            }
        });
        rewind($stream);
        $zip->addFromString($path, stream_get_contents($stream));
        fclose($stream);

        return $count;
    }

    /** @param array<string, int> $tables */
    private function readme(array $tables, int $files): string
    {
        $lines = collect($tables)->map(fn ($count, $table) => sprintf('  %-40s %d', $table, $count))->join("\n");

        return __("Zanix ERP full data export\nMade: :date\n\nrecords/  one CSV per kind of record (invoices, customers, items …)\nlines/    their lines (invoice items, payment lines …), linked by parent_type and parent_id\nusers.csv the users (no passwords)\nfiles/    attached files, by kind of record and record id\n\nCSV files are UTF-8; Excel and LibreOffice open them. Rows per table:\n", ['date' => now()->toDateTimeString()])
            .$lines."\n\n".__('Customers\' private details (passwords, API keys and their files) are not in this export. Copy them from each customer\'s Notes tab.')."\n\n".__('Attached files: :count', ['count' => $files])."\n";
    }
}
