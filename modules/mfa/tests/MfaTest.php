<?php

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SimpleSAML\Module\mfa\Auth\Process\Mfa;

class MfaTest extends TestCase
{
    private string|false $originalRememberMeDuration;

    protected function setUp(): void
    {
        $this->originalRememberMeDuration = getenv('REMEMBER_ME_DURATION');
    }

    protected function tearDown(): void
    {
        if ($this->originalRememberMeDuration === false) {
            putenv('REMEMBER_ME_DURATION');
        } else {
            putenv('REMEMBER_ME_DURATION=' . $this->originalRememberMeDuration);
        }
    }

    public function testMaskEmail()
    {
        $this->assertEquals("j**n@e******.c**", Mfa::maskEmail("john@example.com"));
        $this->assertEquals("j***_s***h@e******.c**", Mfa::maskEmail("john_smith@example.com"));
        $this->assertEquals("t**t@t***.e******.c**", Mfa::maskEmail("test@test.example.com"));
        $this->assertEquals("t@e.c*", Mfa::maskEmail("t@e.cc"));

        // just to be sure it doesn't throw an exception...
        $this->assertEquals("t**t@e******..c**", Mfa::maskEmail("test@example..com"));
        $this->assertEquals("@", Mfa::maskEmail("@"));
    }

    public function testRememberMeDurationDefaultsTo30DaysWhenNotSet()
    {
        putenv('REMEMBER_ME_DURATION');
        $this->assertSame('+30 days', Mfa::getRememberMeDuration());
        $this->assertSame(30, Mfa::getRememberMeDays());
    }

    public function testRememberMeDurationDefaultsTo30DaysWhenEmpty()
    {
        putenv('REMEMBER_ME_DURATION=');
        $this->assertSame('+30 days', Mfa::getRememberMeDuration());
        $this->assertSame(30, Mfa::getRememberMeDays());
    }

    public function testRememberMeDurationUsesEnvVar()
    {
        putenv('REMEMBER_ME_DURATION=+2 weeks');
        $this->assertSame('+2 weeks', Mfa::getRememberMeDuration());
        $this->assertSame(14, Mfa::getRememberMeDays());
    }

    public function testRememberMeDaysIsAtLeastOne()
    {
        putenv('REMEMBER_ME_DURATION=+12 hours');
        $this->assertSame(1, Mfa::getRememberMeDays());
    }

    public function testRememberMeExpireDateUsesGivenDuration()
    {
        $before = strtotime('+7 days');
        $expireDate = Mfa::getRememberMeExpireDate('+7 days');
        $after = strtotime('+7 days');

        $this->assertGreaterThanOrEqual($before, $expireDate);
        $this->assertLessThanOrEqual($after, $expireDate);
    }

    public function testRememberMeExpireDateUsesEnvVarWhenNoDurationGiven()
    {
        putenv('REMEMBER_ME_DURATION=+3 days');
        $before = strtotime('+3 days');
        $expireDate = Mfa::getRememberMeExpireDate();
        $after = strtotime('+3 days');

        $this->assertGreaterThanOrEqual($before, $expireDate);
        $this->assertLessThanOrEqual($after, $expireDate);
    }

    #[DataProvider('invalidRememberMeDurations')]
    public function testRememberMeExpireDateRejectsInvalidDuration(string $duration)
    {
        $this->expectException(InvalidArgumentException::class);
        Mfa::getRememberMeExpireDate($duration);
    }

    public static function invalidRememberMeDurations(): array
    {
        return [
            'unparseable' => ['not a duration'],
            'in the past' => ['-5 days'],
            'now' => ['now'],
        ];
    }

    public function testRememberMeDaysRejectsInvalidEnvVar()
    {
        putenv('REMEMBER_ME_DURATION=not a duration');
        $this->expectException(InvalidArgumentException::class);
        Mfa::getRememberMeDays();
    }
}
