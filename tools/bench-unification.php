<?php

declare(strict_types=1);

use Componenta\Backoff\FixedBackoff;
use Componenta\CQRS\Command\Metadata\ReflectionCommandMetadataProvider;
use Componenta\CQRS\Command\Middleware\OperationHandlerInterface;
use Componenta\CQRS\Command\Middleware\RetryMiddleware;
use Componenta\CQRS\Command\Operation;
use Componenta\CQRS\Command\OperationInterface;
use Componenta\CQRS\Command\OperationResult;
use Componenta\CQRS\Command\Exception\RetryableExceptionInterface;
use Componenta\CQRS\Retry\Attribute\Retry;
use Componenta\Retry\RetryExecutor;

function requireCondition(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

if (($argv[1] ?? '') === '--worker') {
    [$mode, $legacyCqrs, $priorCore, $priorClock] = array_slice($argv, 2, 4);
    $root = dirname(__DIR__);
    $loader = require $root . '/vendor/autoload.php';
    $cqrsSource = match ($mode) {
        'legacy' => $legacyCqrs . '/src',
        'previous', 'clock-optimized', 'unified' => $root . '/src',
        default => throw new InvalidArgumentException('Unknown benchmark worker.'),
    };
    $loader->addPsr4('Componenta\\CQRS\\', $cqrsSource, true);
    $coreSource = match ($mode) {
        'previous', 'clock-optimized' => $priorCore . '/src',
        default => $root . '/vendor/componenta/retry/src',
    };
    $clockSource = $mode === 'previous' ? $priorClock . '/src' : $root . '/vendor/componenta/clock/src';
    $loader->setPsr4('Componenta\\Retry\\', $coreSource);
    $loader->setPsr4('Componenta\\Clock\\', $clockSource);
    foreach ([Componenta\Clock\MonotonicClock::class, Componenta\Clock\Stopwatch::class, Componenta\Clock\Internal\MonotonicInterval::class] as $class) {
        requireCondition(str_starts_with(realpath((new ReflectionClass($class))->getFileName()), $clockSource . DIRECTORY_SEPARATOR), 'Wrong clock source.');
    }
    requireCondition(realpath((new ReflectionClass(RetryMiddleware::class))->getFileName())
        === realpath($cqrsSource . '/Command/Middleware/RetryMiddleware.php'), 'Wrong middleware source.');
    requireCondition(realpath((new ReflectionClass(Retry::class))->getFileName())
        === realpath($cqrsSource . '/Retry/Attribute/Retry.php'), 'Wrong attribute source.');
    if ($mode !== 'legacy') {
        requireCondition(realpath((new ReflectionClass(RetryExecutor::class))->getFileName())
            === realpath($coreSource . '/RetryExecutor.php'), 'Wrong retry executor source.');
    }

    if ($mode === 'legacy') {
        #[Retry(attempts: 3, delayMs: 0, maxDelayMs: 0)]
        final class BenchZeroCommand {}
    } else {
        #[Retry(maxAttempts: 3, backoff: new FixedBackoff(0))]
        final class BenchZeroCommand {}
    }
    #[Retry]
    final class BenchDefaultCommand {}
    final class BenchPlainCommand {}
    final class BenchFailure extends RuntimeException implements RetryableExceptionInterface {}

    $middleware = new RetryMiddleware(new ReflectionCommandMetadataProvider());
    $results = [];
    foreach ([
        'unmarked-success' => [new BenchPlainCommand(), 0],
        'default-success' => [new BenchDefaultCommand(), 0],
        'zero-success' => [new BenchZeroCommand(), 0],
        'recover-one' => [new BenchZeroCommand(), 1],
        'recover-two' => [new BenchZeroCommand(), 2],
        'exhaustion' => [new BenchZeroCommand(), 3],
    ] as $name => [$command, $failures]) {
        $operation = Operation::create($command);
        $success = $operation->withResult(new OperationResult('done'));
        $failure = new BenchFailure('transient');
        $handler = new class($operation, $success, $failure, $failures) implements OperationHandlerInterface {
            public int $calls = 0;
            public function __construct(
                private OperationInterface $input,
                private OperationInterface $result,
                private Throwable $failure,
                private int $failures,
            ) {}
            public function handle(OperationInterface $operation): OperationInterface
            {
                requireCondition($operation === $this->input, 'Original operation changed.');
                if (++$this->calls <= $this->failures) {
                    throw $this->failure;
                }
                return $this->result;
            }
        };

        $invoke = static function () use ($middleware, $operation, $handler, $success, $failure, $failures): void {
            $handler->calls = 0;
            try {
                $result = $middleware->execute($operation, $handler);
                requireCondition($failures < 3 && $result === $success, 'Unexpected successful result.');
            } catch (BenchFailure $error) {
                requireCondition($failures === 3 && $error === $failure, 'Unexpected failure or lost identity.');
            }
            requireCondition($handler->calls === min(3, $failures + 1), 'Wrong attempt count.');
        };
        for ($i = 0; $i < 1000; ++$i) {
            $invoke();
        }
        $start = hrtime(true);
        for ($i = 0; $i < 20_000; ++$i) {
            $invoke();
        }
        $results[$name] = (hrtime(true) - $start) / 20_000;
    }
    echo json_encode(['php' => PHP_VERSION, 'mode' => $mode, 'ns' => $results], JSON_THROW_ON_ERROR), PHP_EOL;
    exit(0);
}

$legacyCqrs = realpath($argv[1] ?? '');
$priorCore = realpath($argv[2] ?? '');
$priorClock = realpath($argv[3] ?? '');
requireCondition($legacyCqrs !== false && $priorCore !== false && $priorClock !== false,
    'Pass the three exact baseline source checkouts.');
requireCondition(is_file($legacyCqrs . '/src/Command/Middleware/RetryMiddleware.php')
    && is_file($priorCore . '/src/RetryExecutor.php') && is_file($priorClock . '/src/Stopwatch.php'), 'Missing baseline source files.');
$modes = ['legacy', 'previous', 'clock-optimized', 'unified'];
$samples = [];
$phpVersion = null;
for ($round = 0; $round < 7; ++$round) {
    // Rotate and reverse order across rounds to mitigate runner drift.
    $offset = $round % count($modes);
    $order = [...array_slice($modes, $offset), ...array_slice($modes, 0, $offset)];
    if ($round % 2 !== 0) { $order = array_reverse($order); }
    foreach ($order as $mode) {
        $process = proc_open([PHP_BINARY, '-d', 'opcache.enable_cli=0', __FILE__, '--worker', $mode, $legacyCqrs, $priorCore, $priorClock],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        requireCondition(is_resource($process), 'Cannot launch benchmark worker.');
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        requireCondition(proc_close($process) === 0 && $error === '', 'Benchmark worker failed: ' . $error);
        $result = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        requireCondition($result['mode'] === $mode, 'Wrong benchmark result.');
        $phpVersion ??= $result['php'];
        requireCondition($phpVersion === $result['php'], 'Different PHP versions.');
        foreach ($result['ns'] as $name => $ns) {
            $samples[$name][$mode][] = $ns;
        }
    }
}
foreach ($samples as $name => $byMode) {
    $medians = [];
    foreach ($modes as $mode) {
        $values = $byMode[$mode];
        sort($values, SORT_NUMERIC);
        requireCondition(count($values) === 7, 'Incomplete benchmark sample.');
        $medians[$mode] = round($values[3], 1);
    }
    echo 'BENCH ', json_encode([
        'scenario' => $name, 'php' => $phpVersion,
        'rounds' => 7, 'iterationsPerRound' => 20_000,
        'medianNs' => $medians,
        'rawNs' => $byMode,
    ], JSON_THROW_ON_ERROR), PHP_EOL;
}
