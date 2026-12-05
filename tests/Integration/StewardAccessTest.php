<?php

declare(strict_types=1);

namespace ChitChat\Tests\Integration;

use ChitChat\Admin\StewardAccess;
use ChitChat\Auth\AuthenticatedUser;
use ChitChat\Auth\AuthService;
use ChitChat\Auth\UserRepository;
use ChitChat\Room\RoomService;

/** Which Stewarding pages each role gets (#456): one rule per page, shared with its API. */
final class StewardAccessTest extends DatabaseTestCase
{
    private const NONE = [
        'administration' => false, 'moderation' => false, 'direct_message_inspection' => false,
        'revision_review' => false, 'system_status' => false, 'operational_settings' => false,
    ];

    public function testEachRoleSeesOnlyThePagesItsApisAllow(): void
    {
        $actors = $this->actors();
        $policies = [
            'both policies off' => [false, 'admin', false, 'admin'],
            'both policies on for administrators' => [true, 'admin', true, 'admin'],
            'both policies on for Super-Administrators' => [true, 'super_admin', true, 'super_admin'],
        ];
        foreach ($policies as $case => [$inspection, $inspectionRole, $review, $reviewRole]) {
            $config = $this->configWith([
                'directMessageInspectionEnabled' => $inspection, 'directMessageInspectionRole' => $inspectionRole,
                'messageRevisionReviewEnabled' => $review, 'messageRevisionReviewRole' => $reviewRole,
            ]);
            $forAdministrators = $inspection && $inspectionRole === 'admin';
            $forSuperAdministrators = $inspection;
            $expected = [
                'Root' => ['administration' => true, 'moderation' => true, 'direct_message_inspection' => $forSuperAdministrators,
                    'revision_review' => $forSuperAdministrators, 'system_status' => true, 'operational_settings' => true],
                'Admin' => self::allowed(['administration' => true, 'moderation' => true, 'direct_message_inspection' => $forAdministrators,
                    'revision_review' => $forAdministrators, 'system_status' => true]),
                'ChatAdmin' => self::allowed(['administration' => true, 'moderation' => true]),
                'GlobalModerator' => self::allowed(['moderation' => true]),
                'Owner' => self::allowed(['administration' => true, 'moderation' => true]),
                'Moderator' => self::allowed(['moderation' => true]),
                // A deleted room's owner can still restore it in admin.php and see its cases.
                'FormerOwner' => self::allowed(['administration' => true, 'moderation' => true]),
                'Member' => self::NONE,
            ];
            foreach ($actors as $name => $actor) {
                self::assertSame($expected[$name], StewardAccess::forUser($this->pdo, $config, $actor), "{$name}, {$case}");
            }
        }
    }

    public function testAGuestGetsNoAnswer(): void
    {
        $guest = new AuthenticatedUser(id: 1, username: 'Guest', roles: [], sessionVersion: 1, guest: true);
        self::assertNull(StewardAccess::forUser($this->pdo, $this->config, $guest));
    }

    public function testThePolicyRoleRuleMatchesTheTwoReviewServices(): void
    {
        $actors = $this->actors();
        foreach (['super_admin', 'admin'] as $role) {
            self::assertTrue(StewardAccess::hasPolicyRole($actors['Root'], $role), $role);
            self::assertSame($role === 'admin', StewardAccess::hasPolicyRole($actors['Admin'], $role), $role);
            foreach (['ChatAdmin', 'GlobalModerator', 'Owner', 'Member'] as $name) {
                self::assertFalse(StewardAccess::hasPolicyRole($actors[$name], $role), "{$name}, {$role}");
            }
        }
    }

    /**
     * NONE with some pages allowed, keeping its key order (assertSame compares it).
     *
     * @param array<string, bool> $pages
     * @return array<string, bool>
     */
    private static function allowed(array $pages): array
    {
        return array_replace(self::NONE, $pages);
    }

    /** @return array<string, AuthenticatedUser> */
    private function actors(): array
    {
        $auth = new AuthService($this->pdo, $this->config);
        $ids = [];
        foreach (['Root', 'Admin', 'ChatAdmin', 'GlobalModerator', 'Owner', 'Moderator', 'FormerOwner', 'Member'] as $index => $name) {
            $ids[$name] = $auth->register($name, "a very secure password {$index}", '127.0.0.' . ($index + 1))->id;
        }
        foreach (['Admin' => 'admin', 'ChatAdmin' => 'chat_admin', 'GlobalModerator' => 'global_moderator'] as $name => $role) {
            $this->pdo->exec("INSERT INTO user_roles (user_id, role) VALUES ({$ids[$name]}, '{$role}')");
        }
        $users = new UserRepository($this->pdo);
        $root = $users->findAuthenticatedById($ids['Root']);
        self::assertNotNull($root);
        self::assertTrue($root->hasRole('super_admin'));
        $rooms = new RoomService($this->pdo);
        // Root creates each room and owns it; the room's steward then takes over, and Root
        // stays a plain member so that its own answer comes only from its global role.
        foreach (['owned' => ['Owner', 'owner'], 'moderated' => ['Moderator', 'moderator'], 'gone' => ['FormerOwner', 'owner']]
            as $key => [$name, $role]) {
            $room = $rooms->create($root, $key, ucfirst($key), '', 'public', 0, 0, '127.0.0.1');
            $this->pdo->exec("UPDATE room_members SET role = 'member' WHERE room_id = {$room->id} AND user_id = {$ids['Root']}");
            $this->pdo->exec("INSERT INTO room_members (room_id, user_id, role) VALUES ({$room->id}, {$ids[$name]}, '{$role}')");
            if ($key === 'gone') {
                $this->pdo->exec("UPDATE rooms SET deleted_at = NOW() WHERE id = {$room->id}");
            }
        }
        // A member of a live room has no stewardship from it.
        $this->pdo->exec("INSERT INTO room_members (room_id, user_id, role) SELECT id, {$ids['Member']}, 'member' FROM rooms WHERE room_key = 'owned'");

        $actors = [];
        foreach ($ids as $name => $id) {
            $actor = $users->findAuthenticatedById($id);
            self::assertNotNull($actor, $name);
            $actors[$name] = $actor;
        }

        return $actors;
    }
}
