<?php

namespace App\Backup;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use League\Flysystem\StorageAttributes;

/**
 * Copie des fichiers envoyés sur le site (captures de paiement, fichiers des leçons, médias des groupes,
 * photos…), en archives ZIP à télécharger depuis l'administration, pour changer d'hébergement.
 *
 * Chaque archive range ses fichiers sous « storage/app/… », exactement là où le site les cherche sur un
 * serveur classique (Hostinger) : il suffit de la décompresser à la racine du site. Les gros dossiers sont
 * coupés en plusieurs parties de PART_BYTES au plus, pour que chaque téléchargement reste court.
 */
class FileBackup
{
    /**
     * Parties de 100 Mo au plus.
     */
    public const int PART_BYTES = 100 * 1024 * 1024;

    /**
     * Dossiers sauvegardés : disque de l'application, place dans l'archive, libellé affiché.
     *
     * @var array<string, array{disk: string, folder: string, label: string}>
     */
    public const array AREAS = [
        'paiements' => ['disk' => 'payment_proofs', 'folder' => 'storage/app/private/payment-proofs', 'label' => 'Captures de paiement (formations et bourse)'],
        'lecons' => ['disk' => 'lesson_resources', 'folder' => 'storage/app/private/lesson-resources', 'label' => 'Fichiers des leçons'],
        'groupes' => ['disk' => 'chat_media', 'folder' => 'storage/app/private/chat', 'label' => 'Photos, notes vocales, vidéos et fichiers des groupes'],
        'publics' => ['disk' => 'public', 'folder' => 'storage/app/public', 'label' => 'Photos de profil, images des formations, témoignages, logo'],
        'voix' => ['disk' => 'ama_voice', 'folder' => 'storage/app/private/ama-voice', 'label' => 'Phrases d\'Ama gardées en mémoire'],
    ];

    /**
     * Liste des fichiers de chaque dossier, découpée en parties.
     *
     * @return array<string, array{label: string, files: int, bytes: int, parts: list<list<array{path: string, size: int}>>}>
     */
    public static function inventory(): array
    {
        $inventory = [];

        foreach (self::AREAS as $key => $area) {
            $files = self::files($area['disk']);

            $inventory[$key] = [
                'label' => $area['label'],
                'files' => count($files),
                'bytes' => array_sum(array_column($files, 'size')),
                'parts' => self::split($files),
            ];
        }

        return $inventory;
    }

    /**
     * @return list<array{path: string, size: int}>
     */
    private static function files(string $disk): array
    {
        $storage = Storage::disk($disk);
        $files = [];

        try {
            $listing = $storage->getDriver()->listContents('', true);

            /** @var StorageAttributes $item */
            foreach ($listing as $item) {
                if (! $item->isFile() || basename($item->path()) === '.gitignore') {
                    continue;
                }

                $size = method_exists($item, 'fileSize') ? $item->fileSize() : null;
                $files[] = ['path' => ltrim($item->path(), '/'), 'size' => (int) ($size ?? $storage->size($item->path()))];
            }
        } catch (\Throwable $exception) {
            report($exception);
        }

        usort($files, fn (array $a, array $b): int => strcmp($a['path'], $b['path']));

        return $files;
    }

    /**
     * @param  list<array{path: string, size: int}>  $files
     * @return list<list<array{path: string, size: int}>>
     */
    private static function split(array $files): array
    {
        $parts = [];
        $current = [];
        $bytes = 0;

        foreach ($files as $file) {
            if ($current !== [] && $bytes + $file['size'] > self::PART_BYTES) {
                $parts[] = $current;
                $current = [];
                $bytes = 0;
            }

            $current[] = $file;
            $bytes += $file['size'];
        }

        if ($current !== []) {
            $parts[] = $current;
        }

        return $parts;
    }

    /**
     * Fabrique l'archive d'une partie dans un fichier temporaire et renvoie son chemin.
     *
     * @param  list<array{path: string, size: int}>  $files
     */
    public static function zip(string $area, array $files, int $part, int $parts): string
    {
        $config = self::AREAS[$area];
        $storage = Storage::disk($config['disk']);

        $directory = storage_path('app/tmp/backup-'.Str::random(16));
        mkdir($directory, 0700, true);
        $zipPath = $directory.'.zip';

        $zip = new \ZipArchive;
        $zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('LISEZ-MOI.txt', self::readme($config['label'], $config['folder'], $part, $parts));

        $missing = [];

        foreach ($files as $index => $file) {
            $name = $config['folder'].'/'.$file['path'];

            try {
                $stream = $storage->readStream($file['path']);
            } catch (\Throwable) {
                $stream = null;
            }

            if (! is_resource($stream)) {
                $missing[] = $file['path'];

                continue;
            }

            // Copie dans un fichier temporaire (la lecture d'un stockage objet est un flux réseau) ;
            // les fichiers sont seulement rangés, sans compression (photos et vidéos le sont déjà).
            $copy = $directory.'/'.$index;
            $target = fopen($copy, 'wb');

            if ($target === false) {
                fclose($stream);
                $missing[] = $file['path'];

                continue;
            }

            stream_copy_to_stream($stream, $target);
            fclose($target);
            fclose($stream);

            $zip->addFile($copy, $name);
            $zip->setCompressionName($name, \ZipArchive::CM_STORE);
        }

        if ($missing !== []) {
            $zip->addFromString('FICHIERS-INTROUVABLES.txt', "Ces fichiers n'ont pas pu être lus au moment de la sauvegarde :\n".implode("\n", $missing)."\n");
        }

        $zip->close();

        foreach (glob($directory.'/*') ?: [] as $copy) {
            @unlink($copy);
        }
        @rmdir($directory);

        return $zipPath;
    }

    private static function readme(string $label, string $folder, int $part, int $parts): string
    {
        return config('app.name')." : sauvegarde des fichiers\n\n"
            ."Contenu : {$label} (partie {$part} sur {$parts}).\n"
            .'Faite le '.now()->format('d/m/Y à H:i')." (heure de Lomé).\n\n"
            ."Pour remettre ces fichiers sur un nouvel hébergement (Hostinger) :\n"
            ."décompressez cette archive à la racine du site. Les fichiers arrivent dans\n"
            ."« {$folder} », là où le site les cherche. Faites de même pour chaque partie.\n";
    }
}
