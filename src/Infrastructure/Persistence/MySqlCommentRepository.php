<?php

declare(strict_types=1);

namespace TuskPress\Infrastructure\Persistence;

use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Tusk\Contracts\Attributes\Service;

/**
 * MySqlCommentRepository — Manages comments (wp_comments).
 */
#[Service(scope: 'request')]
class MySqlCommentRepository
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly string $tablePrefix = 'wp_',
    ) {}

    public function count(string $status = 'approve'): int
    {
        $table = $this->tablePrefix . 'comments';
        $count = $this->em->getConnection()->fetchOne(
            "SELECT COUNT(*) FROM {$table} WHERE comment_approved = ?",
            [$status]
        );

        return is_numeric($count) ? (int) $count : 0;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function findAll(int $perPage = 20, int $page = 1): array
    {
        $table = $this->tablePrefix . 'comments';
        $offset = max(0, ($page - 1) * $perPage);

        return $this->em->getConnection()->fetchAllAssociative(
            "SELECT * FROM {$table} ORDER BY comment_date DESC LIMIT ? OFFSET ?",
            [$perPage, $offset],
            [ParameterType::INTEGER, ParameterType::INTEGER]
        );
    }
}
