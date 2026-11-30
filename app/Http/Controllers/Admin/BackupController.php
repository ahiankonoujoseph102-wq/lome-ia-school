<?php

namespace App\Http\Controllers\Admin;

use App\Admin\ActivityLog;
use App\Backup\DatabaseDump;
use App\Backup\FileBackup;
use App\Enums\AdminAction;
use App\Http\Controllers\Controller;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * « Sauvegarde complète » (admin uniquement) : base de données et fichiers envoyés, à télécharger avant
 * de changer d'hébergement. Le mot de passe est redemandé, la liste des fichiers est figée au moment de
 * la confirmation (les parties ne bougent pas pendant les téléchargements) et chaque téléchargement est
 * noté dans le journal.
 */
class BackupController extends Controller
{
    /**
     * Durée pendant laquelle les boutons restent ouverts après le mot de passe.
     */
    public const int CONFIRMED_MINUTES = 60;

    public function index(Request $request): View
    {
        $inventory = $this->confirmed($request) ? $this->inventory($request) : null;

        return view('site.admin.backup', [
            'inventory' => $inventory,
            'tables' => $inventory === null ? null : count(DatabaseDump::tables()),
            'confirmedUntil' => $this->confirmed($request) ? $request->session()->get('backup.confirmed_until') : null,
        ]);
    }

    public function confirm(Request $request): RedirectResponse
    {
        $request->validate(['current_password' => ['required', 'current_password']], [
            'current_password.required' => 'Confirmez avec votre mot de passe.',
            'current_password.current_password' => 'Mot de passe incorrect.',
        ]);

        $request->session()->put('backup.confirmed_until', now()->addMinutes(self::CONFIRMED_MINUTES)->getTimestamp());
        Cache::put($this->cacheKey($request), FileBackup::inventory(), now()->addMinutes(self::CONFIRMED_MINUTES));

        ActivityLog::record(AdminAction::BackupOpened, 'Sauvegarde complète ouverte (mot de passe confirmé).');

        return redirect()->route('admin.backup.index')->with('status', 'Sauvegarde prête : téléchargez chaque fichier ci-dessous.');
    }

    public function database(Request $request): StreamedResponse|RedirectResponse
    {
        if (! $this->confirmed($request)) {
            return $this->expired();
        }

        ActivityLog::record(AdminAction::BackupDownloaded, 'Sauvegarde téléchargée : base de données.');

        $filename = 'lome-ia-school-base-de-donnees-'.now()->format('Y-m-d-Hi').'.sql.gz';

        return response()->streamDownload(function (): void {
            @set_time_limit(0);
            $gzip = deflate_init(ZLIB_ENCODING_GZIP, ['level' => 6]);

            if ($gzip === false) {
                throw new \RuntimeException('Compression gzip indisponible.');
            }

            DatabaseDump::write(function (string $chunk) use ($gzip): void {
                echo deflate_add($gzip, $chunk, ZLIB_NO_FLUSH);
            });

            echo deflate_add($gzip, '', ZLIB_FINISH);
        }, $filename, [
            'Content-Type' => 'application/gzip',
            'Cache-Control' => 'no-store, private',
        ]);
    }

    public function files(Request $request, string $area, int $part): BinaryFileResponse|RedirectResponse
    {
        abort_unless(isset(FileBackup::AREAS[$area]), 404);

        if (! $this->confirmed($request)) {
            return $this->expired();
        }

        $parts = $this->inventory($request)[$area]['parts'] ?? [];
        abort_unless($part >= 1 && isset($parts[$part - 1]), 404);

        @set_time_limit(0);
        $count = count($parts);
        $zip = FileBackup::zip($area, $parts[$part - 1], $part, $count);

        ActivityLog::record(AdminAction::BackupDownloaded, 'Sauvegarde téléchargée : '.mb_strtolower(FileBackup::AREAS[$area]['label'])." (partie {$part} sur {$count}).");

        return response()->download($zip, "lome-ia-school-fichiers-{$area}-partie-{$part}-sur-{$count}-".now()->format('Y-m-d').'.zip', [
            'Content-Type' => 'application/zip',
            'Cache-Control' => 'no-store, private',
        ])->deleteFileAfterSend();
    }

    private function confirmed(Request $request): bool
    {
        return (int) $request->session()->get('backup.confirmed_until', 0) > now()->getTimestamp();
    }

    /**
     * @return array<string, array{label: string, files: int, bytes: int, parts: list<list<array{path: string, size: int}>>}>
     */
    private function inventory(Request $request): array
    {
        return Cache::remember($this->cacheKey($request), now()->addMinutes(self::CONFIRMED_MINUTES), fn (): array => FileBackup::inventory());
    }

    private function cacheKey(Request $request): string
    {
        return 'backup-inventory:'.$request->user()?->getAuthIdentifier();
    }

    private function expired(): RedirectResponse
    {
        return redirect()->route('admin.backup.index')->withErrors(['current_password' => 'Pour télécharger, confirmez de nouveau avec votre mot de passe.']);
    }
}
