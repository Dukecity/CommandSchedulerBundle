<?php

namespace Dukecity\CommandSchedulerBundle\Tests\Constraints;

use Dukecity\CommandSchedulerBundle\Validator\Constraints\CronExpression;
use Dukecity\CommandSchedulerBundle\Validator\Constraints\CronExpressionValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Validator\Test\ConstraintValidatorTestCase;

/**
 * Class CronExpressionValidatorTest.
 */
class CronExpressionValidatorTest extends ConstraintValidatorTestCase
{
    protected function createValidator(): CronExpressionValidator
    {
        return new CronExpressionValidator();
    }

    #[DataProvider('getValidValues')]
    public function testValidValues(string $value): void
    {
        $this->validator->validate($value, new CronExpression(['message' => '']));

        $this->assertNoViolation();
    }

    /**
     * @return array<int, array<int, string>>
     */
    public static function getValidValues(): array
    {
        return [
            ['* * * * *'],
            ['@daily'],
            ['@yearly'],
            ['*/10 * * * *'],
        ];
    }

    #[DataProvider('getInvalidValues')]
    public function testInvalidValues(string $value): void
    {
        $constraint = new CronExpression(['message' => 'myMessage']);

        $this->validator->validate($value, $constraint);

        if (Kernel::MAJOR_VERSION < 8) {
            $message = 'myMessage';
        } else {
            $message = 'The string "{{ string }}" is not a valid cron expression.';
        }

        $this->buildViolation($message)
            ->setParameter('{{ string }}', $value)
            ->assertRaised();
    }

    /**
     * @return array<int, array<int, string>>
     */
    public static function getInvalidValues(): array
    {
        return [
            ['*/10 * * *'],
            // ['*/5 * * * ?'],
            ['sometimes'],
            ['never'],
            ['*****'],
            ['* * * * * * *'],
            ['* * * * * *'],
        ];
    }

    /**
     * The expression parses, but never matches a date: scheduler:execute could never run the command.
     */
    #[DataProvider('getNeverMatchingValues')]
    public function testNeverMatchingValues(string $value): void
    {
        $constraint = new CronExpression();

        $this->validator->validate($value, $constraint);

        $this->buildViolation($constraint->neverMatchesMessage)
            ->setParameter('{{ string }}', $value)
            ->assertRaised();
    }

    /**
     * @return array<int, array<int, string>>
     */
    public static function getNeverMatchingValues(): array
    {
        return [
            ['0 0 30 2 *'], // February 30th
            ['0 0 31 4 *'], // April 31st
        ];
    }
}
