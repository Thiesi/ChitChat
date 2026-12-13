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
 * reports turn out to be unfounded.
 */
final class ReportCountService
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @return array{subject_known:bool, distinct_reporters:array{last_24_hours:int, last_7_days:int}}
     */
    public function forProviderSubject(string $provider, string $subject): array
    {
        $statement = $this->pdo->prepare(<<<'SQL'
SELECT i.user_id,
       (SELECT COUNT(DISTINCT r.reporter_user_id)
          FROM moderation_reports r
          JOIN moderation_cases c ON c.id = r.case_id
         WHERE c.subject_user_id = i.user_id
           AND r.created_at > NOW() - INTERVAL '24 hours') AS last_24_hours,
       (SELECT COUNT(DISTINCT r.reporter_user_id)
          FROM moderation_reports r
          JOIN moderation_cases c ON c.id = r.case_id
         WHERE c.subject_user_id = i.user_id
           AND r.created_at > NOW() - INTERVAL '7 days') AS last_7_days
FROM user_identities i
WHERE i.provider = :provider AND i.subject = :subject
SQL);
        if ($statement === false) {
            throw new RuntimeException('Unable to prepare report counts.');
        }
        $statement->execute(['provider' => $provider, 'subject' => $subject]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return ['subject_known' => false, 'distinct_reporters' => ['last_24_hours' => 0, 'last_7_days' => 0]];
        }

        return [
            'subject_known' => true,
            'distinct_reporters' => [
                'last_24_hours' => (int) $row['last_24_hours'],
                'last_7_days' => (int) $row['last_7_days'],
            ],
        ];
    }
}
