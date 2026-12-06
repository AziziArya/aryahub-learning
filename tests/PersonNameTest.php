<?php
declare(strict_types=1);

use AryaHub\Modules\Auth\PersonName;

/** The short form of a name that other students see. */
final class PersonNameTest extends TestCase
{
    public function testOthersSeeTheFirstNamesAndTheInitialOfTheLastName(): void
    {
        $cases = [
            'آریا عزیزی' => 'آریا ع.',
            'علی اکبر رضایی' => 'علی اکبر ر.',
            "می\u{200C}نا \u{200C}زارعی" => "می\u{200C}نا ز.",                  // a ZWNJ inside the first name stays, one before the last name's letter is skipped
            "آریا\u{00A0}  عزیزی " => 'آریا ع.',                                // spacing is normalized first
            'Ada Lovelace' => 'Ada L.',
            "Zoë Émile" => 'Zoë É.',
            "Ada  O\u{0301}Brien" => "Ada O\u{0301}.",                             // a combining mark stays with its letter
        ];
        foreach ($cases as $full => $short) { $this->assertSame($short, PersonName::forOthers($full), $full); }
    }

    public function testOldOneWordNamesAndOddNamesAreLeftAlone(): void
    {
        foreach (['Ada', 'آریا', 'X', 'Ada 2', 'Ada -'] as $n) { $this->assertSame($n, PersonName::forOthers($n), $n); }
    }

    public function testOnlyTheOwnerAndAdminsGetTheFullName(): void
    {
        $this->assertSame('آریا عزیزی', PersonName::forViewer('آریا عزیزی', true));
        $this->assertSame('آریا ع.', PersonName::forViewer('آریا عزیزی', false));
        $this->assertSame(null, PersonName::forViewer(null, false));
        $this->assertSame(PersonName::forOthers(PersonName::forOthers('Ada Lovelace')), PersonName::forOthers('Ada Lovelace'), 'idempotent: "Ada L." stays');
    }
}
