<?php

declare(strict_types=1);

namespace ChitChat\Moderation;

use PDO;
use RuntimeException;

/**
 * How many distinct people reported an account recently, for a sign-in provider's account
 * system (#497). Counts only: no reporters, categories or content leave this class.
 *
 * Every report counts whatever its case's status, dismissed included: the reader wants the
 * signal before a moderator has looked, and a burst of reports is a signal even when the
 * reports turn out to be unfounded. Reports from guests are counted apart: guests are cheap
 * to create, so they must not inflate the count of accounts.
 */
final class ReportCountService
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @return array{
     *   subject_known:bool,
     *   distinct_reporters:array{last_24_hours:int, last_7_days:int},
     *   guest_reporters:array{last_24_hours:int, last_7_days:int}
     * }
     */
    public function forProviderSubject(string $provider, string $subject): array
    {
        // One scan of the last seven days' reports about the account; both windows filter it.
        $statement = $this->pdo->prepare(<<<'SQL'
SELECT i.user_id,
       COUNT(DISTINCT r.reporter_user_id) FILTER (WHERE reporter.account_kind = 'member' AND r.created_at > NOW() - INTERVAL '24 hours') AS members_24_hours,
       COUNT(DISTINCT r.reporter_user_id) FILTER (WHERE reporter.account_kind = 'member') AS members_7_days,
       COUNT(DISTINCT r.reporter_user_id) FILTER (WHERE reporter.account_kind = 'guest' AND r.created_at > NOW() - INTERVAL '24 hours') AS guests_24_hours,
       COUNT(DISTINCT r.reporter_user_id) FILTER (WHERE reporter.account_kind = 'guest') AS guests_7_days
FROM user_identities i
LEFT JOIN moderation_cases c ON c.subject_user_id = i.user_id
LEFT JOIN moderation_reports r ON r.case_id = c.id AND r.created_at > NOW() - INTERVAL '7 days'
LEFT JOIN users reporter ON reporter.id = r.reporter_user_id
WHERE i.provider = :provider AND i.subject = :subject
GROUP BY i.user_id
SQL);
        if ($statement === false) {
            throw new RuntimeException('Unable to prepare report counts.');
        }
        $statement->execute(['provider' => $provider, 'subject' => $subject]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return [
                'subject_known' => false,
                'distinct_reporters' => ['last_24_hours' => 0, 'last_7_days' => 0],
                'guest_reporters' => ['last_24_hours' => 0, 'last_7_days' => 0],
            ];
        }

        return [
            'subject_known' => true,
            'distinct_reporters' => [
                'last_24_hours' => (int) $row['members_24_hours'],
                'last_7_days' => (int) $row['members_7_days'],
            ],
            'guest_reporters' => [
                'last_24_hours' => (int) $row['guests_24_hours'],
                'last_7_days' => (int) $row['guests_7_days'],
            ],
        ];
    }
}
