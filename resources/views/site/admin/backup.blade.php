@php
    $size = function (int $bytes): string {
        if ($bytes < 1024 * 1024) {
            return max(1, (int) ceil($bytes / 1024)).' Ko';
        }

        return number_format($bytes / 1024 / 1024, 1, ',', ' ').' Mo';
    };
@endphp

<x-admin.page title="Sauvegarde complète" subtitle="Pour changer d'hébergement sans rien perdre : téléchargez la base de données et tous les fichiers envoyés sur le site, puis gardez-les en lieu sûr (téléphone, Google Drive).">
    <div class="space-y-2 rounded-2xl border border-rose-400/40 bg-rose-500/10 p-4 text-sm text-rose-100" data-test="backup-warning">
        <p class="font-semibold">Avant de supprimer le site de son hébergement</p>
        <ul class="list-disc space-y-1 pl-5">
            <li>Téléchargez la base de données <strong>et</strong> chaque partie des fichiers, juste avant la suppression.</li>
            <li>Vérifiez que chaque fichier téléchargé a bien la taille indiquée ici.</li>
            <li>Copiez aussi, depuis les variables de l'hébergement, la clé <strong>APP_KEY</strong> et la clé <strong>GEMINI_API_KEY</strong> (dans votre gestionnaire de mots de passe, jamais dans une conversation). Sans la même APP_KEY, la double authentification de l'administration ne pourra pas être relue.</li>
        </ul>
    </div>

    @if ($inventory === null)
        <form method="POST" action="{{ route('admin.backup.confirm') }}" class="card space-y-4 p-5 sm:p-6" data-test="backup-confirm">
            @csrf
            <p class="text-sm text-slate-300">La sauvegarde contient toutes les données des élèves. Pour l'ouvrir, confirmez avec votre mot de passe (les boutons restent ouverts une heure).</p>
            <x-admin.password-confirm />
            <button type="submit" class="btn-gold w-full sm:w-auto"><flux:icon.lock-open class="size-5" /> Préparer la sauvegarde</button>
        </form>
    @else
        <p class="text-sm text-slate-400">Boutons ouverts jusqu'à {{ \Illuminate\Support\Carbon::createFromTimestamp($confirmedUntil, config('app.timezone'))->format('H:i') }}. Liste des fichiers figée au moment de la confirmation.</p>

        <section class="card space-y-3 p-5 sm:p-6" data-test="backup-database">
            <h2 class="flex items-center gap-2 font-semibold text-white"><span class="text-gold-300">1.</span> La base de données</h2>
            <p class="text-sm text-slate-400">Comptes, achats, formations, leçons, groupes et messages, réglages, affiliation, consultations… ({{ $tables }} tables). Un seul fichier « .sql.gz ».</p>
            <a href="{{ route('admin.backup.database') }}" class="btn-gold w-full sm:w-auto"><flux:icon.arrow-down-tray class="size-5" /> Télécharger la base de données</a>
        </section>

        <section class="card space-y-4 p-5 sm:p-6" data-test="backup-files">
            <h2 class="flex items-center gap-2 font-semibold text-white"><span class="text-gold-300">2.</span> Les fichiers envoyés</h2>
            <p class="text-sm text-slate-400">Une archive ZIP par partie. Téléchargez-les toutes.</p>

            @foreach ($inventory as $key => $area)
                <div class="space-y-2 rounded-2xl bg-night-900 p-4 ring-1 ring-night-600" data-test="backup-area-{{ $key }}">
                    <p class="font-semibold text-slate-100">{{ $area['label'] }}</p>
                    @if ($area['files'] === 0)
                        <p class="text-sm text-slate-400">Aucun fichier.</p>
                    @else
                        <p class="text-sm text-slate-400">{{ $area['files'] }} {{ $area['files'] > 1 ? 'fichiers' : 'fichier' }}, {{ $size($area['bytes']) }} en tout.</p>
                        <div class="flex flex-wrap gap-2">
                            @foreach ($area['parts'] as $index => $files)
                                <a href="{{ route('admin.backup.files', [$key, $index + 1]) }}" class="btn-ghost">
                                    <flux:icon.arrow-down-tray class="size-4" />
                                    @if (count($area['parts']) > 1) Partie {{ $index + 1 }} sur {{ count($area['parts']) }} @else Télécharger @endif
                                    <span class="text-slate-400">({{ $size(array_sum(array_column($files, 'size'))) }})</span>
                                </a>
                            @endforeach
                        </div>
                    @endif
                </div>
            @endforeach
        </section>

        <section class="card space-y-2 p-5 text-sm text-slate-300 sm:p-6">
            <h2 class="font-semibold text-white"><span class="text-gold-300">3.</span> Plus tard, sur le nouvel hébergement</h2>
            <p>La base de données s'importe dans une base MySQL vide (phpMyAdmin, onglet « Importer »). Chaque archive se décompresse à la racine du site : les fichiers retrouvent leur place. Claude s'en occupe avec vous le jour venu.</p>
        </section>
    @endif
</x-admin.page>
