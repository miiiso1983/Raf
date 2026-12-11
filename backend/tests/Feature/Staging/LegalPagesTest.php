<?php

namespace Tests\Feature\Staging;

use Tests\TestCase;

/** Store listings need a public privacy policy URL and an account deletion URL. */
class LegalPagesTest extends TestCase
{
    public function test_privacy_policy_is_public_in_arabic_and_english(): void
    {
        $this->get('/privacy')->assertOk()->assertSee('سياسة الخصوصية')->assertSee('Privacy Policy')->assertSee('/delete-account');
    }

    public function test_delete_account_page_is_public(): void
    {
        $this->get('/delete-account')->assertOk()->assertSee('حذف حسابك')->assertSee('Delete your RafGo account');
    }
}
