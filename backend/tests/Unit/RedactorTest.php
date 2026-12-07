<?php

namespace Tests\Unit;

use App\Support\Redactor;
use PHPUnit\Framework\TestCase;

class RedactorTest extends TestCase
{
    public function test_identifiers_are_sensitive_but_descriptive_fields_are_not(): void
    {
        foreach (['pan', 'mobile_no', 'accountNumber', 'account_number', 'acct_no', 'account', 'card_no', 'cardNumber', 'api_key', 'Authorization', 'dob', 'email', 'account_id'] as $k) {
            $this->assertTrue(Redactor::keyIsSensitive($k), "$k should be redacted");
        }
        foreach (['accountType', 'account_status', 'accountStatus', 'card_type', 'company', 'memberShortName', 'currentBalance', 'totalAccounts', 'overdueAccounts'] as $k) {
            $this->assertFalse(Redactor::keyIsSensitive($k), "$k should stay visible");
        }
    }
}
