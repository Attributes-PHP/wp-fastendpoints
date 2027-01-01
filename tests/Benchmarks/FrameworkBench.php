<?php

declare(strict_types=1);

namespace Attributes\Wp\FastEndpoints\Tests\Benchmarks;

use Attributes\Strictify\BaseModel;
use Attributes\Strictify\Fields\Sequence;
use Attributes\Wp\FastEndpoints\Endpoint;
use Attributes\Wp\FastEndpoints\Middlewares\ResponseMiddleware;
use Attributes\Wp\FastEndpoints\OpenApi\SpecGenerator;
use Attributes\Wp\FastEndpoints\Options\Query;
use Attributes\Wp\FastEndpoints\Router;
use Attributes\Wp\FastEndpoints\Tests\Models\Post;
use PhpBench\Attributes\BeforeMethods;
use PhpBench\Attributes\Revs;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

#[BeforeMethods('setUp')]
final class FrameworkBench
{
    private WP_REST_Request $request;

    private Endpoint $emptyEndpoint;

    private Endpoint $scalarEndpoint;

    private Endpoint $modelEndpoint;

    private Endpoint $permissionEndpoint;

    private ResponseMiddleware $responseMiddleware;

    private WP_REST_Response $response;

    private array $collectionData;

    private Router $registrationRouter;

    private Router $openApiRouter;

    private SpecGenerator $specGenerator;

    public function setUp(): void
    {
        $payload = [
            'ID' => 10,
            'post_author' => '15',
            'post_title' => 'Hello World',
            'post_status' => 'publish',
            'post_type' => 'post',
        ];
        $this->request = new WP_REST_Request(
            urlParams: ['postId' => '15'],
            queryParams: ['search' => 'fast', 'page' => '2', 'filter' => 'recent'],
            jsonParams: $payload,
            bodyParams: $payload,
        );
        $this->emptyEndpoint = new Endpoint('GET', '/empty', static fn (): array => ['ok' => true]);
        $this->scalarEndpoint = new Endpoint(
            'GET',
            '/scalar',
            static fn (int $postId, string $search, int $page, string $filter): array => [
                'postId' => $postId,
                'search' => $search,
                'page' => $page,
                'filter' => $filter,
            ],
        );
        $this->modelEndpoint = new Endpoint('POST', '/model', static fn (Post $post): array => [
            'ID' => 10,
            'post_author' => $post->postAuthor,
            'post_title' => $post->postTitle,
            'post_status' => $post->postStatus,
            'post_type' => 'post',
        ]);
        $this->modelEndpoint->returns(Post::class);
        $this->permissionEndpoint = new Endpoint('GET', '/permission', static fn (): bool => true);
        $this->permissionEndpoint->permission(static fn (int $postId): bool => $postId > 0);

        $this->collectionData = ['posts' => array_fill(0, 10, $payload)];
        $this->responseMiddleware = new ResponseMiddleware(new PostCollection);
        $this->response = new WP_REST_Response;

        $this->registrationRouter = new Router('api', 'v1');
        $this->registrationRouter->permission(static fn (): bool => true);
        for ($i = 0; $i < 10; $i++) {
            $this->registrationRouter->get("/posts/$i", static fn (): array => ['ok' => true]);
        }

        $this->openApiRouter = new Router('api', 'v1');
        $openApiEndpoint = $this->openApiRouter->get(
            '/posts/(?P<id>[\\d]+)',
            static fn (int $id, #[Query] string $search): array => [],
        );
        $openApiEndpoint->returns(Post::class);
        $this->openApiRouter->registerEndpoints();
        $this->specGenerator = new SpecGenerator('Benchmark', '1.0.0');
    }

    #[Revs(10000)]
    public function benchEmptyEndpoint(): void
    {
        $this->dispatch($this->emptyEndpoint);
    }

    public function benchScalarEndpoint(): void
    {
        $this->dispatch($this->scalarEndpoint);
    }

    #[Revs(500)]
    public function benchModelEndpoint(): void
    {
        $this->dispatch($this->modelEndpoint);
    }

    #[Revs(10000)]
    public function benchPermissionCallback(): void
    {
        $result = $this->permissionEndpoint->permissionCallback($this->request);
        if ($result !== true) {
            throw new \RuntimeException('Permission benchmark failed.');
        }
    }

    #[Revs(200)]
    public function benchResponseCollection(): void
    {
        $this->response->set_data($this->collectionData);
        $result = $this->responseMiddleware->onResponse($this->request, $this->response);
        if ($result instanceof WP_Error) {
            throw new \RuntimeException($result->message);
        }
    }

    #[Revs(10000)]
    public function benchRouterRegistration(): void
    {
        $this->registrationRouter->registerEndpoints();
    }

    #[Revs(1000)]
    public function benchOpenApiGeneration(): void
    {
        $this->specGenerator->generate($this->openApiRouter);
    }

    private function dispatch(Endpoint $endpoint): void
    {
        $result = $endpoint->callback($this->request);
        if (! $result instanceof WP_REST_Response) {
            throw new \RuntimeException('Endpoint benchmark failed.');
        }
    }
}

final class PostCollection extends BaseModel
{
    #[Sequence(Post::class)]
    public array $posts;
}
