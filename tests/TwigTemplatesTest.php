<?php

include __DIR__ . '/../vendor/autoload.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use SimpleSAML\Configuration;
use SimpleSAML\Module;
use SimpleSAML\XHTML\Template;
use Symfony\Bridge\Twig\Command\LintCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

class TwigTemplatesTest extends TestCase
{

    /**
     * Ensure the material theme's Twig templates have valid syntax. SimpleSAMLphp's Twig environment is used so its
     * custom filters (e.g. "trans") are recognized; any existing template name can be used to create it.
     */
    public function testTemplateSyntax()
    {
        // Not the lint target; this only builds the Twig environment SSP renders pages with
        $twig = (new Template(Configuration::getInstance(), 'core:welcome'))->getTwig();

        $lint = new CommandTester(new LintCommand($twig));
        $exitCode = $lint->execute(['filename' => [Module::getModuleDir('material') . '/themes']]);

        $this->assertSame(Command::SUCCESS, $exitCode, $lint->getDisplay());
    }

    /**
     * A user's MFA options do not always have a label, and the "data" of a webauthn option can be a list of keys.
     */
    #[DataProvider('mfaLabelProvider')]
    public function testProfileReviewMfaLabel(array $mfaOption, string $expected)
    {
        $template = new Template(Configuration::getInstance(), 'profilereview:review');
        $template->data['profile_url'] = 'https://profile.example.com';
        $template->data['method_options'] = [];
        $template->data['mfa_options'] = [$mfaOption + ['last_used_utc' => null]];
        $template->data['idp_name'] = 'Test IdP';

        $found = preg_match('#<div class="fw-semibold text-body">(.*?)</div>#s', $template->getContents(), $matches);

        $this->assertSame(1, $found, 'MFA option label not found in the page');
        $this->assertSame($expected, trim(preg_replace('/\s+/', ' ', $matches[1])));
    }

    public static function mfaLabelProvider(): array
    {
        $keys = [['id' => 1, 'label' => 'Key A'], ['id' => 2, 'label' => 'Key B']];

        return [
            'label is used when present' => [
                ['type' => 'webauthn', 'label' => 'My keys', 'count' => 2, 'data' => $keys],
                'My keys (2 available)',
            ],
            'label in data is used when option label is empty' => [
                ['type' => 'webauthn', 'label' => '', 'count' => 1, 'data' => $keys[0]],
                'Key A (1 available)',
            ],
            'webauthn with multiple keys and null label' => [
                ['type' => 'webauthn', 'label' => null, 'count' => 2, 'data' => $keys],
                'Passkey or security key (2 available)',
            ],
            'webauthn with multiple keys and empty label' => [
                ['type' => 'webauthn', 'label' => '', 'count' => 2, 'data' => $keys],
                'Passkey or security key (2 available)',
            ],
            'webauthn with no label or data' => [
                ['type' => 'webauthn', 'count' => 0, 'data' => ''],
                'Passkey or security key (0 available)',
            ],
            'totp with no label' => [
                ['type' => 'totp', 'label' => null, 'data' => []],
                'Authenticator app',
            ],
            'backupcode with no label' => [
                ['type' => 'backupcode', 'label' => null, 'data' => ['count' => 10]],
                'Printable code (10 remaining)',
            ],
            'type without a translated name' => [
                ['type' => 'other', 'label' => null, 'data' => []],
                'other',
            ],
        ];
    }

}
