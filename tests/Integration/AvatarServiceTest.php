<?php

declare(strict_types=1);

namespace ChitChat\Tests\Integration;

use ChitChat\Account\AvatarService;
use ChitChat\Auth\AuthenticatedUser;
use ChitChat\Auth\AuthService;
use ChitChat\Auth\UserRepository;
use ChitChat\Http\ApiException;
use ChitChat\Maintenance\CleanupService;
use ChitChat\Upload\IncomingFile;
use ChitChat\Tests\Support\TemporaryPaths;
use ChitChat\Tests\Support\TestImages;

final class AvatarServiceTest extends DatabaseTestCase
{
    use TemporaryPaths;

    protected function tearDown(): void
    {
        $this->removeTemporaryPaths();
        parent::tearDown();
    }

    protected function setUp(): void
    {
        parent::setUp();
        if (!AvatarService::available()) {
            self::markTestSkipped('GD with WebP support is required for avatar uploads.');
        }
    }

    public function testUploadsAreReencodedToASquareWebpAndSurviveTheOrphanSweep(): void
    {
        [$member] = $this->users();
        $avatars = new AvatarService($this->pdo, $this->config);

        $state = $avatars->upload($member, $this->upload('png', 1200, 800), '127.0.0.1');
        self::assertTrue($state['has_avatar']);
        self::assertIsInt($state['avatar_version']);

        $image = $avatars->imagePath($member->id) ?? self::fail('Expected a stored avatar.');
        $info = getimagesize($image['path']);
        self::assertIsArray($info);
        self::assertSame(['image/webp', 256, 256], [$info['mime'], $info[0], $info[1]]);

        // The orphan sweep knows avatar files and leaves them alone.
        touch($image['path'], time() - 10 * 86400);
        (new CleanupService($this->pdo, $this->config))->run(false);
        self::assertFileExists($image['path']);

        // A new upload replaces the old file.
        $avatars->upload($member, $this->upload('jpg', 300, 500), '127.0.0.1');
        self::assertFileDoesNotExist($image['path']);
        self::assertNotNull($avatars->exportFor($member->id));
    }

    /** #496: the provider picture is saved by cropping the server's own copy, once, and needs no upload trust. */
    public function testAnImportedPictureIsSavedOnceFromTheStashOnlyInsideItsBoundsWithoutUploadTrust(): void
    {
        [$member, $other] = $this->users();
        $avatars = new AvatarService($this->pdo, $this->config);
        $this->pdo->exec('UPDATE system_settings SET uploads_need_trust = TRUE');
        $this->pdo->exec("UPDATE users SET upload_trust_steward = FALSE, upload_trust_steward_at = NOW() WHERE id IN ({$member->id}, {$other->id})");
        try {
            $avatars->upload($member, $this->upload('png', 300, 300), '127.0.0.1');
            self::fail('An untrusted account must not upload a picture.');
        } catch (ApiException $exception) {
            self::assertSame('upload_trust_required', $exception->errorCode);
        }

        $avatars->stashImport($member->id, TestImages::png(400, 300));
        $peeked = $avatars->peekImport($member->id) ?? self::fail('Expected the waiting picture.');
        self::assertSame($peeked, $avatars->peekImport($member->id), 'Looking leaves it waiting.');

        foreach ([[300, 0, 200], [0, 150, 200], [-1, 0, 100], [0, 0, 0], [0, 0, 401]] as [$x, $y, $size]) {
            try {
                $avatars->saveImport($member, $x, $y, $size, '127.0.0.1');
                self::fail("Expected out of bounds: {$x},{$y},{$size}");
            } catch (ApiException $exception) {
                self::assertSame([400, 'validation_error'], [$exception->status, $exception->errorCode]);
            }
        }
        self::assertNotNull($avatars->peekImport($member->id), 'A refused crop leaves the picture waiting.');
        // Only the account's own picture.
        try {
            $avatars->saveImport($other, 0, 0, 100, '127.0.0.1');
            self::fail('Another account has no waiting picture.');
        } catch (ApiException $exception) {
            self::assertSame([404, 'picture_not_found'], [$exception->status, $exception->errorCode]);
        }

        $state = $avatars->saveImport($member, 200, 100, 200, '127.0.0.1');
        self::assertTrue($state['has_avatar']);
        $image = $avatars->imagePath($member->id) ?? self::fail('Expected a stored avatar.');
        $info = getimagesize($image['path']);
        self::assertIsArray($info);
        self::assertSame(['image/webp', 256, 256], [$info['mime'], $info[0], $info[1]]);
        self::assertNull($avatars->peekImport($member->id), 'Saving uses it up.');
        self::assertSame('import', (string) $this->pdo->query("SELECT metadata_json->>'source' FROM audit_log WHERE action = 'account.avatar_updated'")?->fetchColumn());
        try {
            $avatars->saveImport($member, 0, 0, 100, '127.0.0.1');
            self::fail('A picture saves once.');
        } catch (ApiException $exception) {
            self::assertSame([404, 'picture_not_found'], [$exception->status, $exception->errorCode]);
        }
    }

    public function testAPictureReplacedBetweenLookingAndSavingIsRefusedAndNothingIsSaved(): void
    {
        [$member] = $this->users();
        (new AvatarService($this->pdo, $this->config))->stashImport($member->id, TestImages::png(400, 300));
        $config = $this->config;
        // A connection that fetches the picture again (a new stash) just before the save consumes it.
        $racing = new class (sprintf('pgsql:host=%s;port=%d;dbname=%s;sslmode=%s', $config->databaseHost, $config->databasePort,
            $config->databaseName, $config->databaseSslMode), $config->databaseUser, $config->databasePassword) extends \PDO {
            public bool $replaced = false;

            public function __construct(string $dsn, string $user, string $password)
            {
                parent::__construct($dsn, $user, $password, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                    \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC, \PDO::ATTR_EMULATE_PREPARES => false]);
            }

            public function prepare(string $query, array $options = []): \PDOStatement|false
            {
                if (!$this->replaced && str_starts_with($query, 'DELETE FROM avatar_imports')) {
                    $this->replaced = true;
                    parent::exec("UPDATE avatar_imports SET created_at = created_at + interval '1 second'");
                }

                return parent::prepare($query, $options);
            }
        };
        $before = $this->scalar('SELECT COUNT(*) FROM audit_log');
        try {
            (new AvatarService($racing, $this->config))->saveImport($member, 0, 0, 200, '127.0.0.1');
            self::fail('A picture that changed since it was looked at must not be saved.');
        } catch (ApiException $exception) {
            self::assertSame([409, 'picture_changed'], [$exception->status, $exception->errorCode]);
        }
        self::assertTrue($racing->replaced, 'The race happened.');
        self::assertFalse($racing->inTransaction());
        self::assertSame(0, $this->scalar("SELECT COUNT(*) FROM users WHERE avatar_key IS NOT NULL"));
        self::assertSame($before, $this->scalar('SELECT COUNT(*) FROM audit_log'));
        self::assertNotNull((new AvatarService($this->pdo, $this->config))->peekImport($member->id), 'The picture still waits for another try.');
    }

    public function testOnlyTheOwnerOrAGlobalModeratorMayRemoveAPicture(): void
    {
        [$member, $other, $moderator] = $this->users();
        $avatars = new AvatarService($this->pdo, $this->config);
        $avatars->upload($member, $this->upload('png', 400, 400), '127.0.0.1');

        try {
            $avatars->remove($other, $member->id, '127.0.0.2');
            self::fail('Expected another member to be refused.');
        } catch (ApiException $exception) {
            self::assertSame('forbidden', $exception->errorCode);
        }
        self::assertTrue($avatars->profile($moderator, $member->id)['can_remove_avatar']);
        self::assertFalse($avatars->profile($other, $member->id)['can_remove_avatar']);

        $file = ($avatars->imagePath($member->id) ?? self::fail('Expected a stored avatar.'))['path'];
        $avatars->remove($moderator, $member->id, '127.0.0.3');
        self::assertNull($avatars->imagePath($member->id));
        self::assertFileDoesNotExist($file);
        self::assertSame(1, $this->scalar("SELECT COUNT(*) FROM account_notifications WHERE kind = 'avatar_removed' AND user_id = {$member->id}"));
        self::assertSame(1, $this->scalar("SELECT COUNT(*) FROM audit_log WHERE action = 'moderation.avatar_removed'"));

        // Removing your own picture is not a moderation event.
        $avatars->upload($member, $this->upload('png', 64, 64), '127.0.0.1');
        $avatars->remove($member, $member->id, '127.0.0.1');
        self::assertSame(1, $this->scalar("SELECT COUNT(*) FROM account_notifications WHERE kind = 'avatar_removed'"));
    }

    public function testProfilesShowStaffBadgesAndRefuseSvg(): void
    {
        [$member, , $moderator] = $this->users();
        $avatars = new AvatarService($this->pdo, $this->config);

        $profile = $avatars->profile($member, $moderator->id);
        self::assertSame('Global Moderator', $profile['badge']);
        self::assertFalse($profile['has_avatar']);
        self::assertNull($avatars->profile($moderator, $member->id)['badge']);

        $svg = $this->temporaryFile('<svg xmlns="http://www.w3.org/2000/svg" width="8" height="8"><script>alert(1)</script></svg>', 'avatar');
        try {
            $avatars->upload($member, IncomingFile::forTesting('avatar.svg', $svg), '127.0.0.1');
            self::fail('Expected SVG to be refused.');
        } catch (ApiException $exception) {
            self::assertSame('avatar_type_not_allowed', $exception->errorCode);
        }
    }

    public function testClosingAnAccountForGoodRemovesItsPicture(): void
    {
        [$member] = $this->users();
        $avatars = new AvatarService($this->pdo, $this->config);
        $avatars->upload($member, $this->upload('png', 128, 128), '127.0.0.1');
        $file = ($avatars->imagePath($member->id) ?? self::fail('Expected a stored avatar.'))['path'];

        $this->pdo->beginTransaction();
        $key = $avatars->clearForClosure($member->id);
        $this->pdo->commit();
        self::assertIsString($key);
        $avatars->removeFile($key);

        self::assertFileDoesNotExist($file);
        self::assertSame(0, $this->scalar("SELECT COUNT(*) FROM users WHERE id = {$member->id} AND avatar_key IS NOT NULL"));
    }

    /** @return array{AuthenticatedUser, AuthenticatedUser, AuthenticatedUser} */
    private function users(): array
    {
        $auth = new AuthService($this->pdo, $this->config);
        $auth->register('Root', 'a very secure password', '127.0.0.9');
        $member = $auth->register('Member', 'another secure password', '127.0.0.1');
        $other = $auth->register('Other', 'third secure password', '127.0.0.2');
        $moderator = $auth->register('Moderator', 'fourth secure password', '127.0.0.3');
        $this->pdo->exec("INSERT INTO user_roles (user_id, role) VALUES ({$moderator->id}, 'global_moderator')");
        $moderator = (new UserRepository($this->pdo))->findAuthenticatedById($moderator->id) ?? self::fail('Moderator vanished.');

        return [$member, $other, $moderator];
    }

    private function upload(string $type, int $width, int $height): IncomingFile
    {
        $image = imagecreatetruecolor($width, $height);
        self::assertNotFalse($image);
        imagefilledrectangle($image, 0, 0, intdiv($width, 2), intdiv($height, 2), (int) imagecolorallocate($image, 200, 80, 40));
        $path = $this->temporaryFile(label: 'avatar');
        $type === 'png' ? imagepng($image, $path) : imagejpeg($image, $path, 90);
        imagedestroy($image);

        return IncomingFile::forTesting("avatar.{$type}", $path);
    }

    private function scalar(string $sql): int
    {
        $statement = $this->pdo->query($sql);
        return $statement === false ? -1 : (int) $statement->fetchColumn();
    }
}
