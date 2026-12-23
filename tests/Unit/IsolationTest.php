<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Tests\Unit;

use Fiber;
use GouveaTech\Core\Application\Application;
use GouveaTech\Core\Container\Container;
use GouveaTech\Core\Container\Lifetime;
use GouveaTech\Core\Lifecycle\WorkUnitType;
use GouveaTech\Multitenant\InMemoryTenantRegistry;
use GouveaTech\Multitenant\Tenant;
use GouveaTech\Multitenant\TenantId;
use GouveaTech\Multitenant\TenantScope;
use GouveaTech\Queues\Integration\Multitenant\TenantContextMiddleware;
use GouveaTech\Queues\JobContext;
use GouveaTech\Queues\Message;
use GouveaTech\Queues\Middleware\CoreExecutionMiddleware;
use GouveaTech\Queues\Middleware\JobMiddlewarePipeline;
use GouveaTech\Queues\Retry\ExponentialRetryPolicy;
use GouveaTech\Queues\TenantIdentity;
use GouveaTech\Workers\Contract\IsolationGuardInterface;
use GouveaTech\Workers\Exception\IsolationBreachException;
use GouveaTech\Workers\Integration\Core\ApplicationWorkerRunner;
use GouveaTech\Workers\Integration\Multitenant\TenantScopeGuard;
use GouveaTech\Workers\Isolation\CoreScopeGuard;
use GouveaTech\Workers\StopReason;
use GouveaTech\Workers\Tests\Support\CallbackHandler;
use GouveaTech\Workers\Tests\Support\MapHandlerResolver;
use GouveaTech\Workers\Tests\Support\SqliteQueue;
use GouveaTech\Workers\Tests\Support\WorkerBuilder;
use GouveaTech\Workers\WorkerExitCode;
use GouveaTech\Workers\WorkerMode;
use GouveaTech\Workers\WorkerOptions;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

final class IsolationTest extends TestCase
{
    /** @var list<Fiber<mixed, mixed, mixed, mixed>> */
    private static array $leakedFibers = [];

    public function testEveryJobGetsItsOwnCoreScopeAndScopedServicesNeverCrossJobs(): void
    {
        $queue = new SqliteQueue();
        $build = new WorkerBuilder();
        $container = new Container();
        $container->factory('job.state', static fn (): stdClass => new stdClass(), Lifetime::SCOPED);
        $seen = [];
        $handlers = new MapHandlerResolver(['test.scope' => new CallbackHandler(
            static function (JobContext $context, array $payload) use ($container, &$seen): void {
                $state = $container->get('job.state');
                self::assertInstanceOf(stdClass::class, $state);
                $seen[] = [$container->currentScope()?->type, isset($state->owner) ? 'leaked' : 'fresh', spl_object_id($state)];
                $state->owner = $context->messageId();
                if ($payload['fail'] === true) {
                    throw new RuntimeException('fails inside its scope');
                }
            },
        )]);
        foreach ([false, true, false] as $fail) {
            $queue->push(new Message('test.scope', ['fail' => $fail]), $build->time->now());
        }

        $result = $build->build($queue, $handlers, new WorkerOptions(), new ExponentialRetryPolicy(1, 0, 0, 0.0),
            new JobMiddlewarePipeline([new CoreExecutionMiddleware($container)]), [new CoreScopeGuard($container)])->drain();

        self::assertSame(StopReason::QUEUES_EMPTY, $result->reason);
        self::assertCount(3, $seen);
        foreach ($seen as [$type, $freshness]) {
            self::assertSame(WorkUnitType::JOB, $type);
            self::assertSame('fresh', $freshness);
        }
        self::assertSame(0, $container->activeScopeCount(), 'closed after the failing job as well');
    }

    public function testAScopeLeakedByAJobStopsTheWorkerBeforeTheNextJob(): void
    {
        $queue = new SqliteQueue();
        $build = new WorkerBuilder();
        $container = new Container();
        $runs = 0;
        $handlers = new MapHandlerResolver(['test.leak' => new CallbackHandler(
            static function () use ($container, &$runs): void {
                $runs++;
                $fiber = new Fiber(static function () use ($container): void {
                    $container->runInScope(WorkUnitType::FIBER, static function (): void {
                        Fiber::suspend();
                    });
                });
                $fiber->start();
                self::$leakedFibers[] = $fiber;
            },
        )]);
        $queue->push(new Message('test.leak'), $build->time->now());
        $queue->push(new Message('test.leak'), $build->time->now());

        $result = $build->build($queue, $handlers, new WorkerOptions(), null,
            new JobMiddlewarePipeline([new CoreExecutionMiddleware($container)]), [new CoreScopeGuard($container)])->drain();

        self::assertSame(StopReason::ISOLATION_BREACH, $result->reason);
        self::assertSame(WorkerExitCode::SOFTWARE, $result->exitCode());
        self::assertSame(1, $runs, 'no job ran with the leaked scope');
        self::assertSame(1, $queue->count('ready'));
        self::assertSame(IsolationBreachException::class, $result->stats->lastErrorType);
        foreach (self::$leakedFibers as $fiber) {
            $container->closeFiberScopes($fiber);
        }
    }

    public function testTenantsAreActivatedPerJobAndNeverLeakIntoTheNext(): void
    {
        $queue = new SqliteQueue();
        $build = new WorkerBuilder();
        $scope = new TenantScope();
        $registry = new InMemoryTenantRegistry([new Tenant(TenantId::fromText('tenant-a')), new Tenant(TenantId::fromText('tenant-b'))]);
        $seen = [];
        $handlers = new MapHandlerResolver(['test.tenant' => new CallbackHandler(
            static function (JobContext $context, array $payload) use ($scope, &$seen): void {
                $seen[] = [$payload['expected'], $scope->current()?->tenantId()->value()];
                if ($payload['fail'] === true) {
                    throw new RuntimeException('fails inside the tenant');
                }
            },
        )]);
        foreach ([['tenant-a', false], [null, false], ['tenant-b', true], ['tenant-a', false], [null, false], ['tenant-b', false]] as [$tenant, $fail]) {
            $queue->push(new Message('test.tenant', ['expected' => $tenant, 'fail' => $fail], tenant: $tenant === null ? null
                : new TenantIdentity('text', $tenant)), $build->time->now());
        }

        $result = $build->build($queue, $handlers, new WorkerOptions(), new ExponentialRetryPolicy(1, 0, 0, 0.0),
            new JobMiddlewarePipeline([new TenantContextMiddleware($scope, $registry)]), [new TenantScopeGuard($scope)])->drain();

        self::assertSame(StopReason::QUEUES_EMPTY, $result->reason);
        self::assertCount(6, $seen);
        foreach ($seen as [$expected, $active]) {
            self::assertSame($expected, $active);
        }
        self::assertNull($scope->current());
        self::assertSame(5, $result->stats->jobsCompleted);
        self::assertSame(1, $result->stats->jobsDeadLettered);
    }

    public function testAnUnknownTenantNeverReachesTheHandler(): void
    {
        $queue = new SqliteQueue();
        $build = new WorkerBuilder();
        $scope = new TenantScope();
        $registry = new InMemoryTenantRegistry([new Tenant(TenantId::fromText('tenant-a'))]);
        $runs = 0;
        $handlers = new MapHandlerResolver(['test.tenant' => new CallbackHandler(
            static function () use (&$runs): void {
                $runs++;
            },
        )]);
        $queue->push(new Message('test.tenant', tenant: new TenantIdentity('text', 'tenant-ghost')), $build->time->now());

        $result = $build->build($queue, $handlers, new WorkerOptions(), null,
            new JobMiddlewarePipeline([new TenantContextMiddleware($scope, $registry)]), [new TenantScopeGuard($scope)])->drain();

        self::assertSame(0, $runs);
        self::assertSame(1, $result->stats->jobsProcessed);
        self::assertSame(0, $result->stats->jobsCompleted);
        self::assertNull($scope->current());
    }

    public function testATenantLeftActiveOutsideAJobStopsTheWorkerBeforeItReservesAnything(): void
    {
        $queue = new SqliteQueue();
        $build = new WorkerBuilder();
        $scope = new TenantScope();
        $registry = new InMemoryTenantRegistry([new Tenant(TenantId::fromText('tenant-a'))]);
        $runs = 0;
        $handlers = new MapHandlerResolver(['test.tenant' => new CallbackHandler(
            static function () use (&$runs): void {
                $runs++;
            },
        )]);
        $queue->push(new Message('test.tenant'), $build->time->now());
        $worker = $build->build($queue, $handlers, new WorkerOptions(), null, null, [new TenantScopeGuard($scope)]);

        $context = \GouveaTech\Multitenant\TenantContext::fromArray(['version' => 1, 'tenant_id' => TenantId::fromText('tenant-a')->toArray()], $registry);
        $result = $scope->run($context, static fn () => $worker->drain());

        self::assertInstanceOf(\GouveaTech\Workers\WorkerResult::class, $result);
        self::assertSame(StopReason::ISOLATION_BREACH, $result->reason);
        self::assertSame(0, $runs);
        self::assertSame(1, $queue->count('ready'));
    }

    public function testAGuardBreachAfterAJobStopsTheWorker(): void
    {
        $queue = new SqliteQueue();
        $build = new WorkerBuilder();
        $runs = 0;
        $state = new stdClass();
        $state->dirty = false;
        $handlers = new MapHandlerResolver(['test.dirty' => new CallbackHandler(
            static function () use (&$runs, $state): void {
                $runs++;
                $state->dirty = true;
            },
        )]);
        $guard = new class($state) implements IsolationGuardInterface {
            public function __construct(private readonly stdClass $state)
            {
            }

            public function assertClean(): void
            {
                if ($this->state->dirty === true) {
                    throw new IsolationBreachException('static state was modified by a job');
                }
            }
        };
        $queue->push(new Message('test.dirty'), $build->time->now());
        $queue->push(new Message('test.dirty'), $build->time->now());

        $result = $build->build($queue, $handlers, guards: [$guard])->drain();

        self::assertSame(StopReason::ISOLATION_BREACH, $result->reason);
        self::assertSame(1, $runs);
    }

    public function testTheApplicationRunnerNestsJobScopesInOneWorkerScope(): void
    {
        $queue = new SqliteQueue();
        $build = new WorkerBuilder();
        $application = new Application();
        $application->boot();
        $container = $application->container();
        $seen = [];
        $handlers = new MapHandlerResolver(['test.nested' => new CallbackHandler(
            static function () use ($container, &$seen): void {
                $seen[] = [$container->activeScopeCount(), $container->currentScope()?->type];
            },
        )]);
        $queue->push(new Message('test.nested'), $build->time->now());
        $queue->push(new Message('test.nested'), $build->time->now());
        $worker = $build->build($queue, $handlers, new WorkerOptions(), null,
            new JobMiddlewarePipeline([new CoreExecutionMiddleware($container)]), [new CoreScopeGuard($container)]);

        $result = (new ApplicationWorkerRunner($application))->run($worker, WorkerMode::DRAIN);

        self::assertSame(StopReason::QUEUES_EMPTY, $result->reason);
        self::assertSame([[2, WorkUnitType::JOB], [2, WorkUnitType::JOB]], $seen);
        self::assertSame(0, $container->activeScopeCount());
        $application->shutdown();
    }
}
