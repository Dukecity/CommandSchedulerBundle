<?php

namespace Dukecity\CommandSchedulerBundle\Tests\Constraints;

use Dukecity\CommandSchedulerBundle\Service\CommandPolicy;
use Dukecity\CommandSchedulerBundle\Validator\Constraints\AllowedCommand;
use Dukecity\CommandSchedulerBundle\Validator\Constraints\AllowedCommandValidator;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;
use Symfony\Component\Validator\Test\ConstraintValidatorTestCase;

/**
 * @extends ConstraintValidatorTestCase<AllowedCommandValidator>
 */
class AllowedCommandValidatorTest extends ConstraintValidatorTestCase
{
    protected function createValidator(): AllowedCommandValidator
    {
        return new AllowedCommandValidator(new CommandPolicy(excludedCommands: ['cache:clear']));
    }

    public function testAllowedCommand(): void
    {
        $this->validator->validate('about', new AllowedCommand());

        $this->assertNoViolation();
    }

    public function testExcludedCommand(): void
    {
        $constraint = new AllowedCommand();

        $this->validator->validate('cache:clear', $constraint);

        $this->buildViolation($constraint->message)
            ->setParameter('{{ command }}', 'cache:clear')
            ->assertRaised();
    }

    public function testOtherConstraintIsRefused(): void
    {
        $this->expectException(UnexpectedTypeException::class);

        $this->validator->validate('about', new NotBlank());
    }

    public function testValueMustBeAString(): void
    {
        $this->expectException(UnexpectedTypeException::class);

        $this->validator->validate(42, new AllowedCommand());
    }
}
