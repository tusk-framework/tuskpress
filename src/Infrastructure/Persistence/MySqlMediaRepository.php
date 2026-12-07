<?php

declare(strict_types=1);

namespace TuskPress\Infrastructure\Persistence;

use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Tusk\Contracts\Attributes\Service;

/**
 * MySqlMediaRepository — Manages attachments (wp_posts with post_type=attachment).
 */
#[Service(scope: 'request')]
class MySqlMediaRepository
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly string $tablePrefix = 'wp_',
    ) {}

    /**
     * @return array<int, array<string, mixed>>
     */
    public function findAll(int $perPage = 20, int $page = 1): array
    {
        $table = $this->tablePrefix . 'posts';
        $offset = max(0, ($page - 1) * $perPage);

        return $this->em->getConnection()->fetchAllAssociative(
            "SELECT * FROM {$table}
             WHERE post_type = 'attachment' AND post_status != 'trash'
             ORDER BY post_date DESC LIMIT ? OFFSET ?",
            [$perPage, $offset],
            [ParameterType::INTEGER, ParameterType::INTEGER]
        );
    }

    public function count(): int
    {
        $table = $this->tablePrefix . 'posts';
        $count = $this->em->getConnection()->fetchOne(
            "SELECT COUNT(*) FROM {$table}
             WHERE post_type = 'attachment' AND post_status != 'trash'"
        );

        return is_numeric($count) ? (int) $count : 0;
    }
}
