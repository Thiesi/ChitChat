<?php

declare(strict_types=1);

namespace ChitChat\Tests\Integration;

use ChitChat\Audit\AuditLogger;
use ChitChat\Auth\AuthService;
use ChitChat\Moderation\ReportCountService;

/** Report counts for a sign-in provider's account system (#497). */
final class ReportCountServiceTest extends DatabaseTestCase
{
    public function testCountsDistinctReportersOfAnAccountInEachWindowWhateverTheCaseStatus(): void
    {
        $auth = new AuthService($this->pdo, $this->config);
        $subject = $auth->register('Subject', 'a very secure password', '127.0.0.1');
        $other = $auth->register('Other', 'a second secure password', '127.0.0.2');
        $quiet = $auth->register('Quiet', 'a third secure password', '127.0.0.3');
        $a = $auth->register('ReporterA', 'reporter a secure password', '127.0.0.4');
        $b = $auth->register('ReporterB', 'reporter b secure password', '127.0.0.5');
        $c = $auth->register('ReporterC', 'reporter c secure password', '127.0.0.6');
        $this->identity($subject->id, 'networkxxiii', 'sub-subject');
        $this->identity($other->id, 'networkxxiii', 'sub-other');
        $this->identity($quiet->id, 'networkxxiii', 'sub-quiet');

        // A person case: A an hour ago, B three days ago.
        $person = $this->personCase($subject->id);
        $this->report($person, $a->id, '1 hour');
        $this->report($person, $b->id, '3 days');
        // A dismissed message case still counts: A again (counted once), C eight days ago (outside).
        $dismissed = $this->messageCase($subject->id, 9001, $a->id);
        $this->report($dismissed, $a->id, '2 hours');
        $this->report($dismissed, $c->id, '8 days');
        // An open message case: C 25 hours ago (in the week, not the day).
        $open = $this->messageCase($subject->id, 9002, null);
        $this->report($open, $c->id, '25 hours');
        // Someone else's reports never count for the subject.
        $this->report($this->personCase($other->id), $b->id, '1 minute');

        $counts = new ReportCountService($this->pdo);
        self::assertSame(
            ['subject_known' => true, 'distinct_reporters' => ['last_24_hours' => 1, 'last_7_days' => 3]],
            $counts->forProviderSubject('networkxxiii', 'sub-subject'),
        );
        self::assertSame(
            ['subject_known' => true, 'distinct_reporters' => ['last_24_hours' => 1, 'last_7_days' => 1]],
            $counts->forProviderSubject('networkxxiii', 'sub-other'),
        );
        self::assertSame(
            ['subject_known' => true, 'distinct_reporters' => ['last_24_hours' => 0, 'last_7_days' => 0]],
            $counts->forProviderSubject('networkxxiii', 'sub-quiet'),
        );
        // Unknown subjects, and a known subject under another provider, are unknown.
        $unknown = ['subject_known' => false, 'distinct_reporters' => ['last_24_hours' => 0, 'last_7_days' => 0]];
        self::assertSame($unknown, $counts->forProviderSubject('networkxxiii', 'sub-nobody'));
        self::assertSame($unknown, $counts->forProviderSubject('google', 'sub-subject'));
    }

    private function identity(int $userId, string $provider, string $subject): void
    {
        $this->pdo->prepare('INSERT INTO user_identities (user_id, provider, subject) VALUES (?, ?, ?)')
            ->execute([$userId, $provider, $subject]);
    }

    private function personCase(int $subjectUserId): int
    {
        $statement = $this->pdo->prepare(<<<'SQL'
INSERT INTO moderation_cases (subject_kind, scope_key, subject_user_id) VALUES ('user', 'global', ?) RETURNING id
SQL);
        $statement->execute([$subjectUserId]);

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
