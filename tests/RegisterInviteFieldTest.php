<?php
declare(strict_types=1);

/** The registration form asks for the invite code as a required field. Static check; the server rule is tested with the API. */
final class RegisterInviteFieldTest extends TestCase
{
    public function testTheInviteCodeIsNotMarkedOptional(): void
    {
        $js = (string) file_get_contents(dirname(__DIR__) . '/public/assets/js/pages/auth/register.js');
        $this->assertSame(1, preg_match("/field\(\{ id: 'inviteCode'[^\n]*\}\);/", $js, $m));
        $this->assertFalse(str_contains($m[0], 'required: false'), 'field() writes "(optional)" after the label only then');
        $this->assertTrue(str_contains($js, 'field: inviteCode, message: fa.validation.required'), 'an empty code is stopped in the form');
        $fa = (string) file_get_contents(dirname(__DIR__) . '/public/assets/js/core/fa.js');
        $this->assertSame(1, preg_match("/inviteHint: '([^']*)'/", $fa, $hint));
        $this->assertFalse(str_contains($hint[1], 'اختیاری'));
    }

    public function testItSaysRequiredWhenTheSiteAsksForACode(): void
    {
        $js = (string) file_get_contents(dirname(__DIR__) . '/public/assets/js/pages/auth/register.js');
        $this->assertTrue(str_contains($js, 'needed ? fa.auth.inviteCodeRequired : fa.auth.inviteCode'));
        $fa = (string) file_get_contents(dirname(__DIR__) . '/public/assets/js/core/fa.js');
        $this->assertTrue(str_contains($fa, "inviteCodeRequired: 'کد دعوت (اجباری)'"));
        $this->assertTrue(str_contains($fa, "inviteNeeded: 'برای ثبت‌نام، کد دعوت لازم است.'"));
    }
}
