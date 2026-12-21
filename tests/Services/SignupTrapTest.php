<?php

namespace BitApps\BitConnect\Tests\Services;

use BitApps\BitConnect\Services\SignupTrap;
use PHPUnit\Framework\TestCase;

/**
 * The hidden field and the fill time on the portal's registration form.
 *
 * @internal
 *
 * @coversNothing
 */
final class SignupTrapTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['__wp_filters'] = [];
    }

    public function testAPersonWhoTookTheirTimePasses(): void
    {
        $this->assertNull(SignupTrap::refusal(null, 8000));
        $this->assertNull(SignupTrap::refusal('', 3000));
    }

    public function testAFilledHiddenFieldIsRefused(): void
    {
        $this->assertNotNull(SignupTrap::refusal('https://spam.example', 8000));
    }

    public function testAFormFilledTooFastIsRefused(): void
    {
        $this->assertNotNull(SignupTrap::refusal(null, 400));
        $this->assertNotNull(SignupTrap::refusal(null, 0));
    }

    /**
     * A page cache may serve the form from before this check for a while.
     */
    public function testARequestWithoutTheFillTimePasses(): void
    {
        $this->assertNull(SignupTrap::refusal(null, null));
    }

    public function testTheFillTimeCheckCanBeTurnedOff(): void
    {
        $GLOBALS['__wp_filters']['bit_connect_signup_min_fill_time'] = 0;

        $this->assertNull(SignupTrap::refusal(null, 1));
    }
}
