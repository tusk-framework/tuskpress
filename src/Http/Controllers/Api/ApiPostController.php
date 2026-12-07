<?php

declare(strict_types=1);

namespace TuskPress\Http\Controllers\Api;

use Tusk\Contracts\Attributes\Service;

use Tusk\Web\Attribute\Route;
use Tusk\Web\Attribute\Controller;
use Tusk\Web\Http\Request;
use Tusk\Web\Http\Response;
use TuskPress\Domain\Post\PostId;
use TuskPress\Domain\Post\PostQuery;
use TuskPress\Domain\Post\PostStatus;
use TuskPress\Domain\Post\PostType;
use TuskPress\Infrastructure\Persistence\MySqlPostRepository;

/**
 * ApiPostController — REST API /wp-json/wp/v2/posts
 * Compatible with the WP REST API v2.
 */
#[Service(scope: 'request')]
#[Controller]
class ApiPostController
{
    public function __construct(
        private readonly MySqlPostRepository $postRepository,
        private readonly \TuskPress\Infrastructure\Persistence\MySqlOptionRepository $optionRepo
    ) {}

    #[Route('/wp-json/wp/v2/posts', methods: ['GET'])]
    public function index(Request $request): \Psr\Http\Message\ResponseInterface
    {
        $perPage = min(100, max(1, (int) ($request->query['per_page'] ?? 10)));
        $page    = max(1, (int) ($request->query['page'] ?? 1));
        $requestedStatus = $request->query['status'] ?? null;
        $user = $request->getPsrRequest()->getAttribute('user');
        $canViewPrivate = $user instanceof \TuskPress\Domain\User\User && $user->can('edit_posts');

        if ($requestedStatus !== null && $requestedStatus !== 'publish' && !$canViewPrivate) {
            return Response::json([
                'code' => 'rest_forbidden_status',
                'message' => 'Authentication with edit_posts capability is required to view non-published posts.',
                'data' => ['status' => $user === null ? 401 : 403],
            ], $user === null ? 401 : 403);
        }

        $status = $canViewPrivate
            ? (PostStatus::tryFrom((string) ($requestedStatus ?? 'publish')) ?? PostStatus::Publish)
            : PostStatus::Publish;
        $search  = $request->query['search'] ?? null;

        $query = new PostQuery(
            type:    PostType::Post,
            status:  $status,
            perPage: $perPage,
            page:    $page,
            search:  $search,
        );

        $posts = $this->postRepository->findAll($query);
        $total = $this->postRepository->count($query);

        $data = array_map(fn (\TuskPress\Domain\Post\Post $post): array => $this->formatPost($post, $canViewPrivate), $posts);

        return Response::json($data)
            ->withHeader('X-WP-Total', (string) $total)
            ->withHeader('X-WP-TotalPages', (string) ceil($total / $perPage));
    }

    #[Route('/wp-json/wp/v2/posts/{id}', methods: ['GET'])]
    public function show(int $id, Request $request): \Psr\Http\Message\ResponseInterface
    {
        $post = $this->postRepository->findById(new PostId($id));

        if (!$post || !$post->isPublished()) {
            return Response::json(['code' => 'rest_post_invalid_id', 'message' => 'Post not found.'], 404);
        }

        $user = $request->getPsrRequest()->getAttribute('user');
        $canViewPrivate = $user instanceof \TuskPress\Domain\User\User && $user->can('edit_posts');

        return Response::json($this->formatPost($post, $canViewPrivate));
    }

    /**
     * @return array<string, mixed>
     */
    private function formatPost(\TuskPress\Domain\Post\Post $post, bool $canViewProtected = false): array
    {
        $siteUrl = rtrim($this->optionRepo->get('siteurl', 'http://localhost:8000'), '/');
        $homeUrl = rtrim($this->optionRepo->get('home', $siteUrl), '/');
        $postId = $post->id->value ?? $post->idValue ?? 0;
        $authorId = $post->authorId->value ?? $post->authorIdValue;

        $isProtected = $post->isPasswordProtected();
        if ($isProtected && !$canViewProtected) {
            $renderedContent = '';
            $excerptText = '';
        } else {
            $renderedContent = $post->content;
            $excerptText = $post->excerpt;
            if (!$excerptText && $post->content) {
                $words = explode(' ', strip_tags($post->content));
                $excerptText = implode(' ', array_slice($words, 0, 55));
                if (count($words) > 55) {
                    $excerptText .= '...';
                }
            }
        }

        return [
            'id'          => $postId,
            'date'        => $post->createdAt->format('Y-m-d\TH:i:s'),
            'date_gmt'    => $post->createdAt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s'),
            'modified'    => $post->updatedAt->format('Y-m-d\TH:i:s'),
            'modified_gmt' => $post->updatedAt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s'),
            'slug'        => $post->slug,
            'status'      => $post->status->value,
            'type'        => $post->type->value,
            'link'        => $homeUrl . '/' . $post->slug . '/',
            'title'       => ['rendered' => htmlspecialchars($post->title, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')],
            'content'     => ['rendered' => $renderedContent, 'protected' => $isProtected],
            'excerpt'     => ['rendered' => $excerptText, 'protected' => $isProtected],
            'author'      => $authorId,
            'comment_status' => $post->commentStatus,
            'ping_status'   => $post->pingStatus,
            'categories'    => [],
            'tags'          => [],
            '_links' => [
                'self'       => [['href' => $siteUrl . '/wp-json/wp/v2/posts/' . $postId]],
                'collection' => [['href' => $siteUrl . '/wp-json/wp/v2/posts']],
                'author'     => [['href' => $siteUrl . '/wp-json/wp/v2/users/' . $authorId]],
            ],
        ];
    }
}
