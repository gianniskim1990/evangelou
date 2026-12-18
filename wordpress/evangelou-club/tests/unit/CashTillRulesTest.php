<?php
use PHPUnit\Framework\TestCase;

/** STAGE-09 (D35 / D36 / D37): the pure rules of cash at the till: query shapes, masking, references, tokens, copy. */
final class CashTillRulesTest extends TestCase {
    private const SECRET = 'test-secret-not-a-real-key';
    private const SESSION = 'aaaaaaaabbbbbbbbccccccccdddddddd';

    public function test_a_query_is_an_exact_email_a_phone_or_a_surname_never_anything_shorter(): void {
        $this->assertSame(array('ok' => true, 'kind' => 'email', 'value' => 'maria.p@example.gr'), EVC_Cash_Till_Rules::parse_query('  Maria.P@Example.gr '));
        $this->assertSame(array('ok' => true, 'kind' => 'phone', 'value' => '6941234567'), EVC_Cash_Till_Rules::parse_query('+30 694 123 4567'));
        $this->assertSame(array('ok' => true, 'kind' => 'phone', 'value' => '69412345'), EVC_Cash_Till_Rules::parse_query('694 123 45'));
        $this->assertSame(array('ok' => true, 'kind' => 'surname', 'value' => 'Παπα'), EVC_Cash_Till_Rules::parse_query('Παπα'));
        $this->assertSame(array('ok' => true, 'kind' => 'surname', 'value' => 'Ale'), EVC_Cash_Till_Rules::parse_query('Ale'));
        foreach (array('', '   ', 'Πα', 'ab', '6941234', '694-12', '@', 'a@', "Πα\x01πα", 'Πα1', '<script>', str_repeat('Α', 101)) as $bad) {
            $r = EVC_Cash_Till_Rules::parse_query($bad);
            $this->assertFalse($r['ok'], json_encode($bad));
        }
        foreach (array(null, 5, array('Παπα')) as $notString) {
            $this->assertSame(array('ok' => false, 'reason' => 'invalid'), EVC_Cash_Till_Rules::parse_query($notString));
        }
        $this->assertSame('too_short', EVC_Cash_Till_Rules::parse_query('Πα')['reason']);
        $this->assertSame('too_long', EVC_Cash_Till_Rules::parse_query(str_repeat('Α', 101))['reason']);
    }

    public function test_the_limits_are_the_documented_ones(): void {
        $this->assertSame(3, EVC_Cash_Till_Rules::MIN_SURNAME);
        $this->assertSame(8, EVC_Cash_Till_Rules::MIN_PHONE_DIGITS);
        $this->assertSame(5, EVC_Cash_Till_Rules::MAX_RESULTS);
        $this->assertSame(180, EVC_Cash_Till_Rules::TOKEN_TTL);
        $this->assertSame('20,00', EVC_Cash_Till_Rules::AMOUNT_TEXT);
    }

    public function test_masking_and_the_short_name_show_almost_nothing(): void {
        $this->assertSame('m***@g***.com', EVC_Cash_Till_Rules::mask_email('maria.k@gmail.com'));
        $this->assertSame('Π***@e***.uk', EVC_Cash_Till_Rules::mask_email('Πέτρος@example.co.uk'));
        foreach (array('', 'no-at', '@x.gr', 'a@') as $bad) {
            $this->assertSame('***', EVC_Cash_Till_Rules::mask_email($bad), $bad);
        }
        $this->assertStringNotContainsString('maria', EVC_Cash_Till_Rules::mask_email('maria.k@gmail.com'));
        $this->assertSame('Μαρία Κ.', EVC_Cash_Till_Rules::short_name(' Μαρία ', ' Κωνσταντίνου '));
        $this->assertSame('Μαρία', EVC_Cash_Till_Rules::short_name('Μαρία', ''));
    }

    public function test_only_a_customer_role_only_user_with_the_current_terms(): void {
        $this->assertTrue(EVC_Cash_Till_Rules::customer_only(array('customer')));
        foreach (array(array(), array('administrator'), array('customer', 'shop_manager'), array('evc_club_staff'), array('subscriber')) as $roles) {
            $this->assertFalse(EVC_Cash_Till_Rules::customer_only($roles), json_encode($roles));
        }
        $this->assertTrue(EVC_Cash_Till_Rules::terms_accepted(array('version' => EVC_Onboarding_Rules::TERMS_VERSION)));
        foreach (array('', null, array(), array('version' => 'club-terms-v0'), array('version' => 1), 'club-terms-v1') as $meta) {
            $this->assertFalse(EVC_Cash_Till_Rules::terms_accepted($meta), json_encode($meta));
        }
    }

    public function test_a_reference_belongs_to_one_session_and_cannot_be_forged(): void {
        $ref = EVC_Cash_Till_Rules::make_ref(self::SECRET, self::SESSION, 12);
        $this->assertMatchesRegularExpression('/^12\.[0-9a-f]{32}$/', $ref);
        $this->assertSame(12, EVC_Cash_Till_Rules::parse_ref(self::SECRET, self::SESSION, $ref));
        $this->assertSame(0, EVC_Cash_Till_Rules::parse_ref(self::SECRET, 'ffffffffbbbbbbbbccccccccdddddddd', $ref), 'another session');
        $this->assertSame(0, EVC_Cash_Till_Rules::parse_ref('another-secret', self::SESSION, $ref), 'another key');
        $this->assertSame(0, EVC_Cash_Till_Rules::parse_ref(self::SECRET, self::SESSION, '13.' . substr($ref, 3)), 'another user id');
        foreach (array('', '12', '12.', '0.' . str_repeat('0', 32), '12.' . str_repeat('0', 32), '12.' . strtoupper(substr($ref, 3)), null, 12, array($ref)) as $bad) {
            $this->assertSame(0, EVC_Cash_Till_Rules::parse_ref(self::SECRET, self::SESSION, $bad), json_encode($bad));
        }
        $this->assertSame(0, EVC_Cash_Till_Rules::parse_ref('', self::SESSION, '12.' . str_repeat('0', 32)), 'no key: nothing validates');
        $this->assertSame(0, EVC_Cash_Till_Rules::parse_ref(self::SECRET, '', '12.' . str_repeat('0', 32)), 'no session: nothing validates');
    }

    public function test_the_confirmation_token_is_short_lived_and_bound_to_session_and_customer(): void {
        $now = 1790000000;
        $t = EVC_Cash_Till_Rules::make_token(self::SECRET, self::SESSION, 12, $now);
        $this->assertSame(($now + 180) . '.', substr($t, 0, 11));
        $this->assertTrue(EVC_Cash_Till_Rules::token_valid(self::SECRET, self::SESSION, 12, $t, $now));
        $this->assertTrue(EVC_Cash_Till_Rules::token_valid(self::SECRET, self::SESSION, 12, $t, $now + 180), 'valid up to the last second');
        $this->assertFalse(EVC_Cash_Till_Rules::token_valid(self::SECRET, self::SESSION, 12, $t, $now + 181), 'expired');
        $this->assertFalse(EVC_Cash_Till_Rules::token_valid(self::SECRET, self::SESSION, 13, $t, $now), 'another customer');
        $this->assertFalse(EVC_Cash_Till_Rules::token_valid(self::SECRET, 'ffffffffbbbbbbbbccccccccdddddddd', 12, $t, $now), 'another session');
        $this->assertFalse(EVC_Cash_Till_Rules::token_valid('other', self::SESSION, 12, $t, $now), 'another key');
        $far = EVC_Cash_Till_Rules::make_token(self::SECRET, self::SESSION, 12, $now + 100000);
        $this->assertFalse(EVC_Cash_Till_Rules::token_valid(self::SECRET, self::SESSION, 12, $far, $now), 'a token from the far future');
        foreach (array('', 'x', ($now + 100) . '.' . str_repeat('0', 32), null, 5) as $bad) {
            $this->assertFalse(EVC_Cash_Till_Rules::token_valid(self::SECRET, self::SESSION, 12, $bad, $now), json_encode($bad));
        }
        $this->assertFalse(EVC_Cash_Till_Rules::token_valid('', self::SESSION, 12, ($now + 100) . '.' . str_repeat('0', 32), $now));
    }

    public function test_the_secret_is_derived_with_its_own_label_and_never_the_salt(): void {
        $a = EVC_Cash_Till_Rules::derive_secret('salt');
        $this->assertNotSame('salt', $a);
        $this->assertSame(64, strlen($a));
        $this->assertSame('', EVC_Cash_Till_Rules::derive_secret(''));
        $this->assertNotSame($a, EVC_Cash_Till_Rules::derive_secret('salt2'));
    }

    public function test_the_new_evidence_kind_is_known_and_fits_the_column(): void {
        $this->assertContains(EVC_Payment_Evidence::KIND_STAFF_CASH_CONFIRMATION, EVC_Payment_Evidence::kinds());
        $this->assertSame('staff_cash_confirmation', EVC_Payment_Evidence::KIND_STAFF_CASH_CONFIRMATION);
        $this->assertLessThanOrEqual(32, strlen(EVC_Payment_Evidence::KIND_STAFF_CASH_CONFIRMATION), 'evidence_kind is VARCHAR(32)');
        $this->assertContains('manual_confirmation', EVC_Payment_Evidence::kinds());
    }

    public function test_the_greek_copy_has_no_english_word_no_emoji_and_is_in_the_docs(): void {
        $docs = (string) file_get_contents(dirname(__DIR__, 2) . '/docs/cash-till.md');
        $ref = new ReflectionClass('EVC_Cash_Till_Copy');
        $this->assertNotEmpty($ref->getConstants());
        foreach ($ref->getConstants() as $name => $text) {
            $this->assertIsString($text, $name);
            $this->assertSame(0, preg_match('/\p{Extended_Pictographic}/u', $text), $name . ' has no emoji');
            $plain = preg_replace('/e-mail|QR|%s/i', '', $text);
            $this->assertSame(0, preg_match('/[A-Za-z]{3,}/', (string) $plain), $name . ' has no English word');
            $this->assertStringContainsString($text, $docs, $name . ' is printed in docs/cash-till.md');
        }
    }

    public function test_an_expired_token_is_told_apart_from_a_forged_or_foreign_one(): void {
        $now = 1790000000;
        $t = EVC_Cash_Till_Rules::make_token(self::SECRET, self::SESSION, 12, $now);
        $this->assertSame('ok', EVC_Cash_Till_Rules::token_state(self::SECRET, self::SESSION, 12, $t, $now));
        $this->assertSame('ok', EVC_Cash_Till_Rules::token_state(self::SECRET, self::SESSION, 12, $t, $now + 180));
        $this->assertSame('expired', EVC_Cash_Till_Rules::token_state(self::SECRET, self::SESSION, 12, $t, $now + 181));
        $this->assertSame('expired', EVC_Cash_Till_Rules::token_state(self::SECRET, self::SESSION, 12, $t, $now + 100000));
        $this->assertSame('invalid', EVC_Cash_Till_Rules::token_state(self::SECRET, self::SESSION, 13, $t, $now + 500), 'another customer is never «expired»');
        $this->assertSame('invalid', EVC_Cash_Till_Rules::token_state(self::SECRET, 'ffffffffbbbbbbbbccccccccdddddddd', 12, $t, $now + 500), 'another session');
        $this->assertSame('invalid', EVC_Cash_Till_Rules::token_state('other', self::SESSION, 12, $t, $now + 500), 'another key');
        $this->assertSame('invalid', EVC_Cash_Till_Rules::token_state(self::SECRET, self::SESSION, 12, ($now + 500) . '.' . str_repeat('0', 32), $now + 900), 'forged mac');
        $this->assertSame('invalid', EVC_Cash_Till_Rules::token_state(self::SECRET, self::SESSION, 12, 'x', $now));
        $this->assertSame('invalid', EVC_Cash_Till_Rules::token_state(self::SECRET, self::SESSION, 12, null, $now));
        $future = EVC_Cash_Till_Rules::make_token(self::SECRET, self::SESSION, 12, $now + 100000);
        $this->assertSame('invalid', EVC_Cash_Till_Rules::token_state(self::SECRET, self::SESSION, 12, $future, $now), 'dated in the future');
        $this->assertSame('invalid', EVC_Cash_Till_Rules::token_state('', self::SESSION, 12, $t, $now), 'no key never validates');
    }

    public function test_the_search_folding_ignores_case_accents_and_the_final_sigma(): void {
        foreach (array('Παπαδοπουλος', 'ΠΑΠΑΔΟΠΟΥΛΟΣ', 'Παπαδόπουλος', 'παπαδοπούλος', '  Παπαδοπουλός ') as $v) {
            $this->assertSame('παπαδοπουλοσ', EVC_Cash_Till_Rules::fold($v), $v);
        }
        $this->assertSame('παπαδοπουλου', EVC_Cash_Till_Rules::fold('Παπαδοπούλου'));
        $this->assertSame('ιιυ', EVC_Cash_Till_Rules::fold('ΐϊΰ'));
        $this->assertSame('', EVC_Cash_Till_Rules::fold('   '));
    }
}
