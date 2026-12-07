<?php

namespace Tests\Unit;

use App\Organization\Data\IssuedResetCode;
use App\Organization\Services\OrganizationDashboardResetCodeService;
use LogicException;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionParameter;
use SensitiveParameter;

/**
 * The plain reset code must not leak through debug output, serialization or string conversion.
 * Plain PHPUnit test case: no application and no database. The code below is a made-up sample.
 */
class OrganizationIssuedResetCodeTest extends TestCase
{
    private const CODE = '482916';

    private function issued(): IssuedResetCode
    {
        return new IssuedResetCode(7, str_repeat('a', 64), self::CODE);
    }

    public function test_it_gives_the_code_back_only_through_reveal(): void
    {
        $issued = $this->issued();

        $this->assertSame(self::CODE, $issued->reveal());
        $this->assertSame(7, $issued->id());
        $this->assertSame(str_repeat('a', 64), $issued->hash());
    }

    public function test_var_dump_and_print_r_redact_the_code(): void
    {
        ob_start();
        var_dump($this->issued());
        $dump = (string) ob_get_clean();

        $printed = print_r($this->issued(), true);

        $this->assertStringNotContainsString(self::CODE, $dump);
        $this->assertStringContainsString('[REDACTED]', $dump);
        $this->assertStringNotContainsString(self::CODE, $printed);
    }

    public function test_var_export_array_cast_and_json_do_not_contain_the_code(): void
    {
        $issued = $this->issued();

        $this->assertStringNotContainsString(self::CODE, var_export($issued, true));
        $this->assertStringNotContainsString(self::CODE, var_export((array) $issued, true));
        $this->assertStringNotContainsString(self::CODE, (string) json_encode($issued));
        $this->assertStringNotContainsString(self::CODE, (string) json_encode((array) $issued));
    }

    public function test_it_cannot_be_turned_into_a_string(): void
    {
        $this->expectException(\Error::class);

        (string) $this->issued();
    }

    public function test_it_cannot_be_serialized(): void
    {
        $this->expectException(LogicException::class);

        serialize($this->issued());
    }

    public function test_it_cannot_be_unserialized(): void
    {
        $this->expectException(LogicException::class);

        unserialize('O:'.strlen(IssuedResetCode::class).':"'.IssuedResetCode::class.'":0:{}');
    }

    public function test_the_constructor_parameter_that_holds_the_code_is_redacted_from_stack_traces(): void
    {
        $parameter = new ReflectionParameter([IssuedResetCode::class, '__construct'], 'plain');

        $this->assertCount(1, $parameter->getAttributes(SensitiveParameter::class));
        $this->assertFalse($parameter->isPromoted());
    }

    public function test_the_service_methods_that_receive_the_code_or_password_are_redacted_from_stack_traces(): void
    {
        foreach (['code', 'password'] as $name) {
            $parameter = new ReflectionParameter([OrganizationDashboardResetCodeService::class, 'confirm'], $name);

            $this->assertCount(1, $parameter->getAttributes(SensitiveParameter::class), "confirm() \${$name}");
        }

        $attempt = new ReflectionMethod(OrganizationDashboardResetCodeService::class, 'attemptConfirm');

        foreach ($attempt->getParameters() as $parameter) {
            if (in_array($parameter->getName(), ['code', 'password'], true)) {
                $this->assertCount(1, $parameter->getAttributes(SensitiveParameter::class), "attemptConfirm() \${$parameter->getName()}");
            }
        }
    }
}
