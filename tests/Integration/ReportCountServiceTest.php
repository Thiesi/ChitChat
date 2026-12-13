<?php

declare(strict_types=1);

namespace ChitChat\Tests\Integration;

use ChitChat\Account\AccountClosureService;
use ChitChat\Audit\AuditLogger;
use ChitChat\Auth\AuthenticatedUser;
use ChitChat\Auth\AuthService;
use ChitChat\Auth\GuestService;
use ChitChat\Moderation\ReportCountService;

/** Report counts for a sign-in provider's account system (#497). */
final class ReportCountServiceTest extends DatabaseTestCase
{
    public function testCountsDistinctReportersOfAnAccountInEachWindowWhateverTheCaseStatus(): void
    {
        $auth = new AuthService($this->pdo, $this->config);
        $root = $auth->register('Root', 'a very secure password', '127.0.0.9');
        $subject = $auth->register('Subject', 'a fourth secure password', '127.0.0.1');
        $other = $auth->register('Other', 'a second secure password', '127.0.0.2');
        $quiet = $auth->register('Quiet', 'a third secure password', '127.0.0.3');
        $a = $auth->register('ReporterA', 'reporter a secure password', '127.0.0.4');
        $b = $auth->register('ReporterB', 'reporter b secure password', '127.0.0.5');
        $c = $auth->register('ReporterC', 'reporter c secure password', '127.0.0.6');
        $d = $auth->register('ReporterD', 'reporter d secure password', '127.0.0.7');
        $this->identity($subject->id, 'networkxxiii', 'sub-subject');
        $this->identity($other->id, 'networkxxiii', 'sub-other');
        $this->identity($quiet->id, 'networkxxiii', 'sub-quiet');
        $this->pdo->exec('UPDATE system_settings SET guest_access_enabled = TRUE WHERE id = 1');
        $guests = new GuestService($this->pdo);
        $guestOne = $guests->start('10.0.0.1');
        $guestTwo = $guests->start('10.0.0.2');
        $room = $this->room($root->id);

        // A global person case: A an hour ago, B three days ago.
        $person = $this->personCase($subject->id);
        $this->report($person, $a->id, '1 hour');
        $this->report($person, $b->id, '3 days');
        // A dismissed direct-message case still counts: A again (counted once), C eight days ago (outside).
        $dismissed = $this->messageCase($subject->id, 9001, $a->id);
        $this->report($dismissed, $a->id, '2 hours');
        $this->report($dismissed, $c->id, '8 days');
        // An open direct-message case: C 25 hours ago (in the week, not the day).
        $open = $this->messageCase($subject->id, 9002, null);
        $this->report($open, $c->id, '25 hours');
        // A room-message case and a room-scoped person case count too: D in the day, B again.
        $this->report($this->roomMessageCase($subject->id, $room, 9003), $d->id, '30 minutes');
        $this->report($this->personCase($subject->id, $room), $b->id, '2 days');
        // Guests are counted apart, however many cases they report in.
        $this->report($person, $guestOne->id, '10 minutes');
        $this->report($open, $guestOne->id, '20 minutes');
        $this->report($dismissed, $guestTwo->id, '4 days');
        // Someone else's reports never count for the subject.
        $this->report($this->personCase($other->id), $b->id, '1 minute');

        $counts = new ReportCountService($this->pdo);
        self::assertSame($this->counts(true, [2, 4], [1, 2]), $counts->forProviderSubject('networkxxiii', 'sub-subject'));
        self::assertSame($this->counts(true, [1, 1], [0, 0]), $counts->forProviderSubject('networkxxiii', 'sub-other'));
        self::assertSame($this->counts(true, [0, 0], [0, 0]), $counts->forProviderSubject('networkxxiii', 'sub-quiet'));
        // Unknown subjects, and a known subject under another provider, are unknown.
        self::assertSame($this->counts(false, [0, 0], [0, 0]), $counts->forProviderSubject('networkxxiii', 'sub-nobody'));
        self::assertSame($this->counts(false, [0, 0], [0, 0]), $counts->forProviderSubject('google', 'sub-subject'));

        // A reporter whose account closes still counts: the report stays.
        $this->closeForGood($a);
        self::assertSame($this->counts(true, [2, 4], [1, 2]), $counts->forProviderSubject('networkxxiii', 'sub-subject'));
        // A subject whose account closes becomes unknown: its sign-in connection is gone.
        $this->closeForGood($subject);
        self::assertSame($this->counts(false, [0, 0], [0, 0]), $counts->forProviderSubject('networkxxiii', 'sub-subject'));
    }

    /**
     * @param array{int, int} $members
     * @param array{int, int} $guests
     * @return array<string, mixed>
     */
    private function counts(bool $known, array $members, array $guests): array
    {
        return [
            'subject_known' => $known,
            'distinct_reporters' => ['last_24_hours' => $members[0], 'last_7_days' => $members[1]],
            'guest_reporters' => ['last_24_hours' => $guests[0], 'last_7_days' => $guests[1]],
        ];
    }

    private function closeForGood(AuthenticatedUser $user): void
    {
        $closures = new AccountClosureService($this->pdo, $this->config);
        $closures->request($user, '127.0.0.8');
        $this->pdo->exec("UPDATE users SET closure_requested_at = NOW() - INTERVAL '2 days', closure_finalizes_at = NOW() - INTERVAL '1 day' WHERE id = {$user->id}");
        $this->pdo->exec("UPDATE account_closures SET requested_at = NOW() - INTERVAL '2 days', finalizes_at = NOW() - INTERVAL '1 day' WHERE user_id = {$user->id}");
        self::assertSame(1, $closures->finalizeDue());
    }

    private function room(int $createdBy): int
    {
        $statement = $this->pdo->prepare(<<<'SQL'
INSERT INTO rooms (room_key, name, info_line, visibility, minimum_age, created_by)
VALUES ('report-count-room', 'Report count room', 'Report count test', 'public', 0, ?)
RETURNING id
SQL);
        $statement->execute([$createdBy]);

        return (int) $statement->fetchColumn();
    }

    private function roomMessageCase(int $subjectUserId, int $roomId, int $messageId): int
    {
        $statement = $this->pdo->prepare(<<<'SQL'
INSERT INTO moderation_cases (message_kind, message_id, room_id, subject_user_id) VALUES ('room', ?, ?, ?) RETURNING id
SQL);
        $statement->execute([$messageId, $roomId, $subjectUserId]);

        return (int) $statement->fetchColumn();
    }

    private function identity(int $userId, string $provider, string $subject): void
    {
        $this->pdo->prepare('INSERT INTO user_identities (user_id, provider, subject) VALUES (?, ?, ?)')
            ->execute([$userId, $provider, $subject]);
    }

    /** A person case, global or scoped to a room. */
    private function personCase(int $subjectUserId, ?int $roomId = null): int
    {
        $statement = $this->pdo->prepare(<<<'SQL'
INSERT INTO moderation_cases (subject_kind, scope_key, room_id, subject_user_id) VALUES ('user', ?, ?, ?) RETURNING id
SQL);
        $statement->execute([$roomId === null ? 'global' : 'room:' . $roomId, $roomId, $subjectUserId]);

        return (int) $statement->fetchColumn();
    }

    /** A direct-message case; closed as dismissed when $dismissedBy is given. */
    private function messageCase(int $subjectUserId, int $messageId, ?int $dismissedBy): int
    {
        $statement = $this->pdo->prepare(<<<'SQL'
INSERT INTO moderation_cases (message_kind, message_id, subject_user_id, status, resolved_by_user_id, resolved_at, resolution_code)
VALUES ('direct', ?, ?, ?, ?, CASE WHEN CAST(? AS boolean) THEN NOW() END, ?)
RETURNING id
SQL);
        $dismissed = $dismissedBy !== null;
        // A closed case must reference its closure audit entry (checked at commit), which the
        // audit insert links: both in one transaction, as the moderation service does.
        $this->pdo->beginTransaction();
        $statement->execute([$messageId, $subjectUserId, $dismissed ? 'dismissed' : 'open', $dismissedBy,
            $dismissed ? 'true' : 'false', $dismissed ? 'no_violation' : null]);
        $caseId = (int) $statement->fetchColumn();
        if ($dismissed) {
            (new AuditLogger($this->pdo))->log($dismissedBy, 'moderation.case_closed', 'moderation_case', (string) $caseId,
                ['status' => 'dismissed'], '127.0.0.1');
        }
        $this->pdo->commit();

        return $caseId;
    }

    private function report(int $caseId, int $reporterId, string $ago): void
    {
        $this->pdo->prepare(<<<'SQL'
INSERT INTO moderation_reports (case_id, reporter_user_id, category, created_at)
VALUES (?, ?, 'spam', NOW() - CAST(? AS interval))
SQL)->execute([$caseId, $reporterId, $ago]);
    }
}
