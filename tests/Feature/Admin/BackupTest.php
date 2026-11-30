<?php

namespace Tests\Feature\Admin;

use App\Backup\FileBackup;
use App\Enums\AdminAction;
use App\Mail\SecurityAlertMail;
use App\Models\AdminActivity;
use App\Models\Formation;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;

class BackupTest extends AdminTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        foreach (FileBackup::AREAS as $area) {
            Storage::fake($area['disk']);
        }
    }

    private function confirmed(): static
    {
        $this->actingAs($this->admin)->post(route('admin.backup.confirm'), ['current_password' => 'password'])
            ->assertRedirect(route('admin.backup.index'));

        return $this;
    }

    public function test_only_the_admin_can_open_the_backup_and_the_password_is_required(): void
    {
        $this->get(route('admin.backup.index'))->assertRedirect(route('login'));
        $this->actingAs($this->moderator())->get(route('admin.backup.index'))->assertForbidden();
        $this->actingAs(User::factory()->create())->get(route('admin.backup.database'))->assertForbidden();

        $this->actingAs($this->admin)->get(route('admin.backup.index'))
            ->assertOk()->assertSee('data-test="backup-confirm"', false)->assertDontSee('data-test="backup-database"', false);

        // Sans mot de passe confirmé, aucun téléchargement.
        $this->actingAs($this->admin)->get(route('admin.backup.database'))->assertRedirect(route('admin.backup.index'));

        $this->actingAs($this->admin)->post(route('admin.backup.confirm'), ['current_password' => 'mauvais'])
            ->assertSessionHasErrors('current_password');
        $this->assertFalse(AdminActivity::query()->where('action', AdminAction::BackupOpened)->exists());
    }

    public function test_confirming_sends_a_security_alert_and_shows_the_downloads(): void
    {
        Storage::disk('payment_proofs')->put('2026/capture.jpg', 'image');

        $this->confirmed();

        $this->assertDatabaseHas('admin_activities', ['action' => AdminAction::BackupOpened->value]);
        Mail::assertQueued(SecurityAlertMail::class);

        $this->actingAs($this->admin)->get(route('admin.backup.index'))
            ->assertOk()
            ->assertSee('data-test="backup-database"', false)
            ->assertSee('1 fichier', false)
            ->assertSee('APP_KEY');
    }

    public function test_the_database_dump_contains_every_table_and_row(): void
    {
        Formation::factory()->create(['title' => "Formation d'essai « accents » \\ test"]);

        $this->confirmed();
        $response = $this->actingAs($this->admin)->get(route('admin.backup.database'));
        $response->assertOk()->assertHeader('Content-Type', 'application/gzip');

        $sql = (string) gzdecode((string) $response->streamedContent());

        $this->assertStringContainsString('SET FOREIGN_KEY_CHECKS=0;', $sql);
        $this->assertStringContainsString('DROP TABLE IF EXISTS `users`;', $sql);
        $this->assertStringContainsString('INSERT INTO `formations`', $sql);
        $this->assertStringContainsString('INSERT INTO `migrations`', $sql);
        $this->assertStringContainsString('Joseph Admin', $sql);
        $this->assertStringContainsString('accents', $sql);
        $this->assertStringNotContainsString('DROP TABLE IF EXISTS `cache`;', $sql);
        $this->assertStringEndsWith("-- Fin de la sauvegarde\n", $sql);
        $this->assertDatabaseHas('admin_activities', ['action' => AdminAction::BackupDownloaded->value]);
    }

    public function test_the_dump_can_be_imported_back_into_an_empty_database(): void
    {
        Formation::factory()->create(['title' => "L'IA pour tous"]);

        $this->confirmed();
        $sql = (string) gzdecode((string) $this->actingAs($this->admin)->get(route('admin.backup.database'))->streamedContent());

        // Les instructions MySQL propres (SET …) sont retirées : SQLite ne les connaît pas.
        $sqlite = preg_replace('/^SET [^\n]*\n/m', '', $sql);
        $pdo = new \PDO('sqlite::memory:');
        $pdo->exec((string) $sqlite);

        $this->assertSame(1, (int) $pdo->query("select count(*) from formations where title = 'L''IA pour tous'")->fetchColumn());
        $this->assertSame(1, (int) $pdo->query("select count(*) from users where name = 'Joseph Admin'")->fetchColumn());
        $this->assertSame(Formation::query()->count(), (int) $pdo->query('select count(*) from formations')->fetchColumn());
    }

    public function test_files_are_zipped_where_the_site_looks_for_them(): void
    {
        Storage::disk('payment_proofs')->put('2026/capture.jpg', 'capture');
        Storage::disk('chat_media')->put('groupe-1/note.m4a', 'voix');
        Storage::disk('public')->put('avatars/photo.jpg', 'photo');

        $this->confirmed();

        $response = $this->actingAs($this->admin)->get(route('admin.backup.files', ['paiements', 1]));
        $response->assertOk();
        $path = $response->baseResponse->getFile()->getPathname();

        $zip = new \ZipArchive;
        $zip->open($path);
        $this->assertSame('capture', $zip->getFromName('storage/app/private/payment-proofs/2026/capture.jpg'));
        $this->assertNotFalse($zip->getFromName('LISEZ-MOI.txt'));
        $zip->close();

        $this->actingAs($this->admin)->get(route('admin.backup.files', ['groupes', 1]))->assertOk();
        $this->actingAs($this->admin)->get(route('admin.backup.files', ['publics', 1]))->assertOk();

        // Partie qui n'existe pas, dossier inconnu.
        $this->actingAs($this->admin)->get(route('admin.backup.files', ['lecons', 1]))->assertNotFound();
        $this->actingAs($this->admin)->get(route('admin.backup.files', ['inconnu', 1]))->assertNotFound();
    }

    public function test_big_folders_are_split_into_parts(): void
    {
        $files = [];
        foreach ([60, 60, 30] as $index => $megabytes) {
            $files[] = ['path' => "f{$index}", 'size' => $megabytes * 1024 * 1024];
        }

        $split = (new \ReflectionMethod(FileBackup::class, 'split'))->invoke(null, $files);

        $this->assertCount(2, $split);
        $this->assertSame(['f0'], array_column($split[0], 'path'));
        $this->assertSame(['f1', 'f2'], array_column($split[1], 'path'));
    }

    public function test_uploaded_files_are_counted(): void
    {
        Storage::disk('lesson_resources')->putFileAs('', UploadedFile::fake()->create('cours.pdf', 10), 'cours.pdf');

        $inventory = FileBackup::inventory();

        $this->assertSame(1, $inventory['lecons']['files']);
        $this->assertSame(0, $inventory['groupes']['files']);
        $this->assertCount(1, $inventory['lecons']['parts']);
    }
}
