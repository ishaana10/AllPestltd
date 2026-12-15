<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/** The sign-in page: All Pest branding, no platform tagline, a pest-control backdrop, and the developer credit. */
final class ApLoginPageTest extends TestCase
{
    private function src(string $rel): string { return (string)file_get_contents(dirname(__DIR__, 3) . '/' . $rel); }

    public function testNoLowCodeTaglineAndTheDeveloperCreditIsShown(): void
    {
        $v = $this->src('views/login.php');
        $this->assertFalse(stripos($v, 'low-code') !== false, 'the platform tagline is gone');
        $this->assertTrue(str_contains($v, 'Developed by'));
        $this->assertTrue(str_contains($v, 'href="https://nuvistechnologies.com.fj"'));
        $this->assertTrue(str_contains($v, 'nuvistechnologies.com.fj</a>'));
        $this->assertTrue(str_contains($v, 'on Nuvis StudioX'));
        $this->assertTrue(str_contains($v, 'rel="noopener noreferrer"'), 'the outside link cannot reach back into the page');
    }

    public function testBackdropIsOurOwnArtworkAndIsLoadedOnTheSignInPage(): void
    {
        $css = $this->src('assets/css/allpest-login.css');
        $this->assertTrue(str_contains($css, 'allpest-login-pattern.svg'));
        $this->assertTrue(str_contains($css, '.nu-login'));
        $this->assertTrue(str_contains($css, '.nu-login-foot'));
                $this->assertTrue(substr_count($this->src('views/login.php'), 'nu-orb nu-orb-') === 3, 'three gradient glows');
        $this->assertTrue(str_contains($css, 'backdrop-filter'), 'frosted card');
        $this->assertTrue(str_contains($css, 'prefers-reduced-motion: reduce'), 'motion respects the setting');
        $this->assertTrue(str_contains($this->src('index.php'), 'assets/css/allpest-login.css'));
        $svg = $this->src('assets/img/allpest-login-pattern.svg');
        $dom = new DOMDocument();
        $this->assertTrue($dom->loadXML($svg) !== false, 'the artwork is valid SVG');
        $this->assertFalse(stripos($svg, '<script') !== false || stripos($svg, 'http://') !== false && !str_contains($svg, 'www.w3.org'), 'no scripts or outside references');
    }

    public function testForgotPasswordSitsBelowTheSignInButton(): void
    {
        $v = $this->src('views/login.php');
        $btn = strpos($v, 'name="login_submit"');
        $forgot = strpos($v, 'toggleForgotView(true)');
        $this->assertTrue($btn !== false && $forgot !== false && $forgot > $btn, 'forgot link comes after the Sign In button');
        $this->assertTrue(strpos($v, '<?php if ($forgotPasswordEnabled): ?>') < $forgot, 'still only shown when enabled');
    }

    public function testTheFormKeepsWorking(): void
    {
        $v = $this->src('views/login.php');
        foreach (['name="username"', 'name="password"', 'name="login_submit"', 'name="nu_csrf"', 'toggleForgotView', 'Sign In'] as $n) {
            $this->assertTrue(str_contains($v, $n), "login keeps $n");
        }
    }
}
