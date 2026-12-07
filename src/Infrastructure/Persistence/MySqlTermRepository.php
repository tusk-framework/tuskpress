<?php

declare(strict_types=1);

namespace TuskPress\Infrastructure\Persistence;

use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Tusk\Contracts\Attributes\Service;

/**
 * MySqlTermRepository — Manages terms/taxonomies (wp_terms, wp_term_taxonomy).
 */
#[Service(scope: 'request')]
class MySqlTermRepository
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly string $tablePrefix = 'wp_',
    ) {}

    /**
     * @return array<int, array<string, mixed>>
     */
    public function findByTaxonomy(string $taxonomy, int $perPage = 100): array
    {
        $terms = $this->tablePrefix . 'terms';
        $taxonomyTable = $this->tablePrefix . 'term_taxonomy';

        return $this->em->getConnection()->fetchAllAssociative(
            "SELECT t.*, tt.description, tt.parent, tt.count
             FROM {$terms} t
             INNER JOIN {$taxonomyTable} tt ON t.term_id = tt.term_id
             WHERE tt.taxonomy = ?
             ORDER BY t.name ASC
             LIMIT ?",
            [$taxonomy, $perPage],
            [ParameterType::STRING, ParameterType::INTEGER]
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findBySlug(string $slug, string $taxonomy): ?array
    {
        $terms = $this->tablePrefix . 'terms';
        $taxonomyTable = $this->tablePrefix . 'term_taxonomy';

        $row = $this->em->getConnection()->fetchAssociative(
            "SELECT t.*, tt.description, tt.parent, tt.count
             FROM {$terms} t
             INNER JOIN {$taxonomyTable} tt ON t.term_id = tt.term_id
             WHERE t.slug = ? AND tt.taxonomy = ?",
            [$slug, $taxonomy]
        );

        return $row !== false ? $row : null;
    }
}
