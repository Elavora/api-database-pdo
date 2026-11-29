<?php

declare(strict_types=1);

namespace Elavora\Api\Extension\DatabasePdo;

use InvalidArgumentException;
use PDOException;
use Throwable;

/**
 * Executor opcional que repete uma operacao de banco quando ela falha por erro transitorio.
 */
final class TransientRetry
{
    private const array TRANSIENT_SQLSTATES = ['40P01', '40001'];

    /** @var callable(): (float|int) */
    private $now;

    /** @var callable(int): void */
    private $sleep;

    /** @var callable(int, int): int */
    private $random;

    /**
     * @param (callable(): (float|int))|null $now Milissegundos monotonicos.
     * @param (callable(int): void)|null $sleep Dorme N milissegundos.
     * @param (callable(int, int): int)|null $random Inteiro entre min e max, inclusive.
     */
    public function __construct(
        private readonly PdoDatabase $database,
        private readonly int $attempts = 3,
        private readonly int $budgetMilliseconds = 2000,
        private readonly int $minDelayMilliseconds = 20,
        private readonly int $maxDelayMilliseconds = 60,
        ?callable $now = null,
        ?callable $sleep = null,
        ?callable $random = null,
    ) {
        self::assertAttempts($attempts);
        self::assertBudget($budgetMilliseconds);

        if ($minDelayMilliseconds < 0 || $minDelayMilliseconds > $maxDelayMilliseconds) {
            throw new InvalidArgumentException(
                'O atraso minimo deve ser >= 0 e nao maior que o atraso maximo.',
            );
        }

        $this->now = $now ?? static fn (): float => hrtime(true) / 1_000_000;
        $this->sleep = $sleep ?? static function (int $milliseconds): void {
            usleep($milliseconds * 1000);
        };
        $this->random = $random ?? random_int(...);
    }

    /**
     * Executa $operation repetindo-a em falhas transitorias fora de transacao.
     *
     * @throws Throwable A excecao original da ultima falha.
     */
    public function run(callable $operation, ?int $attempts = null, ?int $budgetMilliseconds = null): mixed
    {
        $attempts ??= $this->attempts;
        $budgetMilliseconds ??= $this->budgetMilliseconds;
        self::assertAttempts($attempts);
        self::assertBudget($budgetMilliseconds);

        $start = ($this->now)();
        $executions = 0;

        while (true) {
            ++$executions;

            try {
                return $operation();
            } catch (Throwable $exception) {
                if (!self::isTransient($exception)
                    || $this->database->connection()->inTransaction()
                    || $executions >= $attempts
                ) {
                    throw $exception;
                }

                $factor = 2 ** ($executions - 1);
                $wait = ($this->random)(
                    $this->minDelayMilliseconds * $factor,
                    $this->maxDelayMilliseconds * $factor,
                );

                if ((($this->now)() - $start) + $wait > $budgetMilliseconds) {
                    throw $exception;
                }

                ($this->sleep)($wait);
            }
        }
    }

    /**
     * Indica se a excecao e um deadlock ou falha de serializacao.
     */
    public static function isTransient(Throwable $exception): bool
    {
        if (!$exception instanceof PDOException) {
            return false;
        }

        $sqlstate = $exception->errorInfo[0] ?? null;
        $sqlstate = $exception->errorInfo === null ? (string) $exception->getCode() : (string) $sqlstate;

        return in_array($sqlstate, self::TRANSIENT_SQLSTATES, true);
    }

    private static function assertAttempts(int $attempts): void
    {
        if ($attempts < 1) {
            throw new InvalidArgumentException('O numero de tentativas deve ser >= 1.');
        }
    }

    private static function assertBudget(int $budgetMilliseconds): void
    {
        if ($budgetMilliseconds < 0) {
            throw new InvalidArgumentException('O orcamento de tempo nao pode ser negativo.');
        }
    }
}
