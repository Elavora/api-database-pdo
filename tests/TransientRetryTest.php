<?php

declare(strict_types=1);

use Elavora\Api\Extension\DatabasePdo\PdoDatabase;
use Elavora\Api\Extension\DatabasePdo\TransientRetry;
use PHPUnit\Framework\TestCase;

final class TransientRetryTest extends TestCase
{
    private PdoDatabase $database;

    /** @var list<int> */
    private array $sleeps = [];

    /** @var list<array{int, int}> */
    private array $randomCalls = [];

    private int|float $clock = 0;

    protected function setUp(): void
    {
        $this->database = new PdoDatabase(new PDO('sqlite::memory:'));
        $this->sleeps = [];
        $this->randomCalls = [];
        $this->clock = 0;
    }

    /**
     * Executor com relogio, sono e sorteio falsos. O sorteio devolve sempre o minimo da janela,
     * a menos que $pick seja informado.
     */
    private function retry(
        int $attempts = 3,
        int $budget = 2000,
        int $min = 20,
        int $max = 60,
        ?callable $pick = null,
    ): TransientRetry {
        return new TransientRetry(
            $this->database,
            $attempts,
            $budget,
            $min,
            $max,
            fn () => $this->clock,
            function (int $ms): void {
                $this->sleeps[] = $ms;
                $this->clock += $ms;
            },
            function (int $lo, int $hi) use ($pick): int {
                $this->randomCalls[] = [$lo, $hi];

                return $pick !== null ? $pick($lo, $hi) : $lo;
            },
        );
    }

    private static function pdoException(string $sqlstate): PDOException
    {
        $exception = new PDOException('falha ' . $sqlstate);
        $exception->errorInfo = [$sqlstate, 1, 'falha ' . $sqlstate];

        return $exception;
    }

    private static function setCode(Throwable $exception, string $code): void
    {
        $property = new ReflectionProperty(Exception::class, 'code');
        $property->setValue($exception, $code);
    }

    // isTransient

    public function testIsTransientForDeadlockAndSerialization(): void
    {
        self::assertTrue(TransientRetry::isTransient(self::pdoException('40P01')));
        self::assertTrue(TransientRetry::isTransient(self::pdoException('40001')));
    }

    public function testIsNotTransientForOtherSqlstate(): void
    {
        self::assertFalse(TransientRetry::isTransient(self::pdoException('23505')));
        self::assertFalse(TransientRetry::isTransient(self::pdoException('HY000')));
    }

    public function testIsNotTransientForPdoExceptionWithoutRecognizedSqlstate(): void
    {
        self::assertFalse(TransientRetry::isTransient(new PDOException('sem estado')));
    }

    public function testIsTransientFallsBackToCodeWhenErrorInfoIsNull(): void
    {
        $exception = new PDOException('por codigo');
        self::setCode($exception, '40001');
        $exception->errorInfo = null;

        self::assertTrue(TransientRetry::isTransient($exception));
    }

    public function testErrorInfoTakesPrecedenceOverCode(): void
    {
        $exception = self::pdoException('23505');
        self::setCode($exception, '40001');

        self::assertFalse(TransientRetry::isTransient($exception));
    }

    public function testIsNotTransientForNonPdoThrowables(): void
    {
        self::assertFalse(TransientRetry::isTransient(new RuntimeException('x')));
        self::assertFalse(TransientRetry::isTransient(new TypeError('x')));
    }

    public function testIsNotTransientWhenPdoExceptionIsOnlyPrevious(): void
    {
        $wrapper = new RuntimeException('embrulho', 0, self::pdoException('40P01'));

        self::assertFalse(TransientRetry::isTransient($wrapper));
    }

    // run: caminhos basicos

    public function testSuccessReturnsValueWithoutSleeping(): void
    {
        $calls = 0;
        $result = $this->retry()->run(function () use (&$calls) {
            $calls++;

            return 'ok';
        });

        self::assertSame('ok', $result);
        self::assertSame(1, $calls);
        self::assertSame([], $this->sleeps);
    }

    public function testNullReturnPassesThrough(): void
    {
        self::assertNull($this->retry()->run(static fn () => null));
    }

    public function testOperationIsCalledWithoutArguments(): void
    {
        $args = null;
        $this->retry()->run(function () use (&$args) {
            $args = func_get_args();
        });

        self::assertSame([], $args);
    }

    public function testAcceptsAnyCallable(): void
    {
        self::assertSame(3, $this->retry()->run([new ArrayObject([1, 2, 3]), 'count']));
    }

    public function testRetriesDeadlockAndSucceedsOnSecondAttempt(): void
    {
        $calls = 0;
        $result = $this->retry()->run(function () use (&$calls) {
            $calls++;
            if ($calls === 1) {
                throw self::pdoException('40P01');
            }

            return 'segunda';
        });

        self::assertSame('segunda', $result);
        self::assertSame(2, $calls);
        self::assertCount(1, $this->sleeps);
    }

    public function testExhaustsAttemptsAndRethrowsSameInstanceOfLastFailure(): void
    {
        $thrown = [];
        $calls = 0;

        try {
            $this->retry()->run(function () use (&$calls, &$thrown) {
                $calls++;
                $thrown[] = $e = self::pdoException('40001');

                throw $e;
            });
            self::fail('Deveria lancar');
        } catch (PDOException $caught) {
            self::assertSame($thrown[2], $caught);
            self::assertNotSame($thrown[0], $caught);
            self::assertSame('40001', $caught->errorInfo[0]);
        }

        self::assertSame(3, $calls);
        self::assertCount(2, $this->sleeps);
    }

    public function testNonTransientSqlstateRunsOnceWithoutSleep(): void
    {
        $calls = 0;
        $exception = self::pdoException('23505');

        try {
            $this->retry()->run(function () use (&$calls, $exception) {
                $calls++;

                throw $exception;
            });
            self::fail('Deveria lancar');
        } catch (PDOException $caught) {
            self::assertSame($exception, $caught);
        }

        self::assertSame(1, $calls);
        self::assertSame([], $this->sleeps);
    }

    public function testRuntimeExceptionRunsOnceWithoutSleep(): void
    {
        $calls = 0;
        $exception = new RuntimeException('x');

        try {
            $this->retry()->run(function () use (&$calls, $exception) {
                $calls++;

                throw $exception;
            });
            self::fail('Deveria lancar');
        } catch (RuntimeException $caught) {
            self::assertSame($exception, $caught);
        }

        self::assertSame(1, $calls);
        self::assertSame([], $this->sleeps);
    }

    // attempts

    public function testAttemptsOneMeansNoRetry(): void
    {
        $calls = 0;
        $exception = self::pdoException('40P01');

        try {
            $this->retry()->run(function () use (&$calls, $exception) {
                $calls++;

                throw $exception;
            }, 1);
            self::fail('Deveria lancar');
        } catch (PDOException $caught) {
            self::assertSame($exception, $caught);
        }

        self::assertSame(1, $calls);
        self::assertSame([], $this->sleeps);
    }

    public function testRunAttemptsOverridesConstructor(): void
    {
        $calls = 0;

        try {
            $this->retry(2)->run(function () use (&$calls) {
                $calls++;

                throw self::pdoException('40P01');
            }, 5);
        } catch (PDOException) {
        }

        self::assertSame(5, $calls);
        self::assertCount(4, $this->sleeps);
    }

    public function testConstructorAttemptsIsUsedWhenRunPassesNull(): void
    {
        $calls = 0;

        try {
            $this->retry(2)->run(function () use (&$calls) {
                $calls++;

                throw self::pdoException('40P01');
            });
        } catch (PDOException) {
        }

        self::assertSame(2, $calls);
    }

    // orcamento

    public function testZeroBudgetPreventsAnyRetry(): void
    {
        $calls = 0;

        try {
            $this->retry()->run(function () use (&$calls) {
                $calls++;

                throw self::pdoException('40P01');
            }, 5, 0);
            self::fail('Deveria lancar');
        } catch (PDOException) {
        }

        self::assertSame(1, $calls);
        self::assertSame([], $this->sleeps);
    }

    public function testBudgetEqualToSpentPlusWaitStillSleeps(): void
    {
        $calls = 0;
        $result = $this->retry(3, 20)->run(function () use (&$calls) {
            $calls++;
            if ($calls === 1) {
                throw self::pdoException('40P01');
            }

            return 'ok';
        });

        self::assertSame('ok', $result);
        self::assertSame([20], $this->sleeps);
    }

    public function testBudgetExceededByOneMillisecondRethrowsWithoutSleeping(): void
    {
        $calls = 0;

        try {
            $this->retry(3, 19)->run(function () use (&$calls) {
                $calls++;

                throw self::pdoException('40P01');
            });
            self::fail('Deveria lancar');
        } catch (PDOException) {
        }

        self::assertSame(1, $calls);
        self::assertSame([], $this->sleeps);
    }

    public function testSpentTimeIncludesOperationDuration(): void
    {
        $calls = 0;

        try {
            $this->retry(3, 100)->run(function () use (&$calls) {
                $calls++;
                $this->clock += 90; // a operacao gasta 90 ms; espera de 20 estoura 100

                throw self::pdoException('40P01');
            });
            self::fail('Deveria lancar');
        } catch (PDOException) {
        }

        self::assertSame(1, $calls);
        self::assertSame([], $this->sleeps);
    }

    public function testSpentTimeIsMeasuredFromStartOfRunNotFromClockZero(): void
    {
        $this->clock = 1_000_000;
        $calls = 0;

        $result = $this->retry(3, 50)->run(function () use (&$calls) {
            $calls++;
            if ($calls === 1) {
                throw self::pdoException('40P01');
            }

            return 'ok';
        });

        self::assertSame('ok', $result);
        self::assertSame([20], $this->sleeps);
    }

    public function testBudgetRunsOutBetweenRetries(): void
    {
        // esperas 20 e depois 40: gasto 20 + 40 = 60; orcamento 59 permite so a primeira espera.
        $calls = 0;

        try {
            $this->retry(5, 59)->run(function () use (&$calls) {
                $calls++;

                throw self::pdoException('40P01');
            });
            self::fail('Deveria lancar');
        } catch (PDOException) {
        }

        self::assertSame(2, $calls);
        self::assertSame([20], $this->sleeps);
    }

    // jitter

    public function testRandomReceivesDoublingWindows(): void
    {
        try {
            $this->retry(4)->run(static function () {
                throw self::pdoException('40P01');
            });
        } catch (PDOException) {
        }

        self::assertSame([[20, 60], [40, 120], [80, 240]], $this->randomCalls);
    }

    public function testSleepReceivesExactlyWhatRandomReturned(): void
    {
        $values = [37, 91];

        try {
            $this->retry(3, 2000, 20, 60, function () use (&$values): int {
                return array_shift($values);
            })->run(static function () {
                throw self::pdoException('40001');
            });
        } catch (PDOException) {
        }

        self::assertSame([37, 91], $this->sleeps);
    }

    public function testCustomDelayBoundsAreUsed(): void
    {
        try {
            $this->retry(3, 2000, 5, 7)->run(static function () {
                throw self::pdoException('40P01');
            });
        } catch (PDOException) {
        }

        self::assertSame([[5, 7], [10, 14]], $this->randomCalls);
    }

    public function testRandomIsNotCalledWhenNoRetryHappens(): void
    {
        try {
            $this->retry()->run(static function () {
                throw new RuntimeException('x');
            });
        } catch (RuntimeException) {
        }

        self::assertSame([], $this->randomCalls);
    }

    public function testBudgetUsesTheDrawnWait(): void
    {
        // sorteio devolve o maximo (60); orcamento 59 nao tolera.
        $calls = 0;

        try {
            $this->retry(3, 59, 20, 60, fn (int $lo, int $hi): int => $hi)->run(function () use (&$calls) {
                $calls++;

                throw self::pdoException('40P01');
            });
        } catch (PDOException) {
        }

        self::assertSame(1, $calls);
        self::assertSame([], $this->sleeps);
    }

    public function testDefaultsWorkWithoutInjectedClockSleepAndRandom(): void
    {
        $retry = new TransientRetry($this->database, 2, 2000, 0, 0);
        $calls = 0;

        $result = $retry->run(function () use (&$calls) {
            $calls++;
            if ($calls === 1) {
                throw self::pdoException('40P01');
            }

            return 'ok';
        });

        self::assertSame('ok', $result);
        self::assertSame(2, $calls);
    }

    // transacao

    public function testOpenTransactionRethrowsFirstTransientFailure(): void
    {
        $this->database->begin();
        $calls = 0;
        $exception = self::pdoException('40P01');

        try {
            $this->retry()->run(function () use (&$calls, $exception) {
                $calls++;

                throw $exception;
            });
            self::fail('Deveria lancar');
        } catch (PDOException $caught) {
            self::assertSame($exception, $caught);
        }

        self::assertSame(1, $calls);
        self::assertSame([], $this->sleeps);
        self::assertTrue($this->database->connection()->inTransaction());
    }

    public function testOperationThatOpensAndClosesOwnTransactionIsRetried(): void
    {
        $calls = 0;

        $result = $this->retry()->run(function () use (&$calls) {
            $calls++;
            $this->database->begin();
            if ($calls === 1) {
                $this->database->rollback();

                throw self::pdoException('40P01');
            }
            $this->database->commit();

            return 'ok';
        });

        self::assertSame('ok', $result);
        self::assertSame(2, $calls);
        self::assertCount(1, $this->sleeps);
    }

    public function testFailureWithTransactionStillOpenInsideOperationIsNotRetried(): void
    {
        $calls = 0;
        $exception = self::pdoException('40001');

        try {
            $this->retry()->run(function () use (&$calls, $exception) {
                $calls++;
                $this->database->begin();

                throw $exception;
            });
            self::fail('Deveria lancar');
        } catch (PDOException $caught) {
            self::assertSame($exception, $caught);
        } finally {
            if ($this->database->connection()->inTransaction()) {
                $this->database->rollback();
            }
        }

        self::assertSame(1, $calls);
        self::assertSame([], $this->sleeps);
    }

    public function testTransactionIsCheckedOnEveryFailure(): void
    {
        $calls = 0;
        $exception = self::pdoException('40P01');

        try {
            $this->retry()->run(function () use (&$calls, $exception) {
                $calls++;
                if ($calls === 2) {
                    $this->database->begin(); // na 2a falha a transacao esta aberta

                    throw $exception;
                }

                throw self::pdoException('40P01');
            });
            self::fail('Deveria lancar');
        } catch (PDOException $caught) {
            self::assertSame($exception, $caught);
        } finally {
            if ($this->database->connection()->inTransaction()) {
                $this->database->rollback();
            }
        }

        self::assertSame(2, $calls);
        self::assertCount(1, $this->sleeps);
    }

    // validacao

    public function testConstructorRejectsAttemptsBelowOne(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new TransientRetry($this->database, 0);
    }

    public function testConstructorRejectsNegativeBudget(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new TransientRetry($this->database, 3, -1);
    }

    public function testConstructorRejectsNegativeMinDelay(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new TransientRetry($this->database, 3, 2000, -1, 60);
    }

    public function testConstructorRejectsMinGreaterThanMax(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new TransientRetry($this->database, 3, 2000, 61, 60);
    }

    public function testConstructorAcceptsMinEqualToMaxAndZeroBudget(): void
    {
        self::assertInstanceOf(TransientRetry::class, new TransientRetry($this->database, 1, 0, 10, 10));
    }

    public function testRunRejectsAttemptsBelowOneWithoutCallingOperation(): void
    {
        $calls = 0;

        try {
            $this->retry()->run(function () use (&$calls) {
                $calls++;
            }, 0);
            self::fail('Deveria lancar');
        } catch (InvalidArgumentException) {
        }

        self::assertSame(0, $calls);
    }

    public function testRunRejectsNegativeBudgetWithoutCallingOperation(): void
    {
        $calls = 0;

        try {
            $this->retry()->run(function () use (&$calls) {
                $calls++;
            }, 3, -1);
            self::fail('Deveria lancar');
        } catch (InvalidArgumentException) {
        }

        self::assertSame(0, $calls);
    }
}
