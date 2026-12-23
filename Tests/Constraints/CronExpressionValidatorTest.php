<?php

namespace Dukecity\CommandSchedulerBundle\Tests\Constraints;

use Dukecity\CommandSchedulerBundle\Validator\Constraints\CronExpression;
use Dukecity\CommandSchedulerBundle\Validator\Constraints\CronExpressionValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Test\ConstraintValidatorTestCase;

/**
 * @extends ConstraintValidatorTestCase<CronExpressionValidator>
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
        $constraint = new CronExpression();

        $this->validator->validate($value, $constraint);

        $this->buildViolation($constraint->message)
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

    public function testValueMustBeAString(): void
    {
        $this->validator->validate(42, new CronExpression());

        $this->buildViolation('This value should be of type string.')->assertRaised();
    }

    public function testOtherConstraintIsIgnored(): void
    {
        $this->validator->validate('not a cron', new NotBlank());

        $this->assertNoViolation();
    }
}
