<?php

/**
 * @file plugins/generic/orcidManualEntry/tests/TypeWithOAuthTest.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class TypeWithOAuthTest
 *
 * @brief Typing an iD while ORCID OAuth is on: only where the journal allows it,
 *        never over an authenticated iD, and never removing one.
 */

namespace APP\plugins\generic\orcidManualEntry\tests;

use APP\author\Author;
use APP\plugins\generic\orcidManualEntry\OrcidManualEntryPlugin;
use PHPUnit\Framework\Attributes\CoversClass;
use PKP\components\forms\FieldOrcid;
use PKP\components\forms\publication\ContributorForm;
use PKP\tests\PKPTestCase;

#[CoversClass(OrcidManualEntryPlugin::class)]
class TypeWithOAuthTest extends PKPTestCase
{
    private const ORCID = 'https://orcid.org/0000-0002-1825-0097';
    private const OTHER = 'https://orcid.org/0000-0001-5109-3700';

    /** The error the core raises whenever an iD is sent with a contributor. */
    private const CORE_ERROR = ['orcid' => ['core']];

    /** A plugin in a journal with ORCID OAuth on, for someone who may type or not. */
    protected function plugin(bool $canType): OrcidManualEntryPlugin
    {
        return new class ($canType) extends OrcidManualEntryPlugin {
            public function __construct(private bool $canType)
            {
                parent::__construct();
            }

            protected function orcidOAuthActive(): bool
            {
                return true;
            }

            public function canTypeWithOAuth(): bool
            {
                return $this->canType;
            }
        };
    }

    protected function author(?string $orcid, bool $verified = false, ?string $token = null): Author
    {
        $author = new Author();
        $author->setData('orcid', $orcid);
        $author->setData('orcidIsVerified', $verified);
        $author->setData('orcidAccessToken', $token);

        return $author;
    }

    /** Validates and saves as the endpoint does; returns [errors, iD stored]. */
    protected function save(OrcidManualEntryPlugin $plugin, Author $current, array $props, array $errors): array
    {
        $plugin->allowManualOrcid('Author::validate', [&$errors, $current, $props]);
        $new = clone $current;
        if (!$errors) {
            $plugin->applyOrcidOnEdit('Author::edit', [$new, $current, $props]);
        }

        return [$errors, $new->getData('orcid')];
    }

    public function testItIsOffUntilTheJournalTurnsItOn(): void
    {
        $this->assertFalse(OrcidManualEntryPlugin::DEFAULTS['typeWithOAuth']);
    }

    public function testWhoMayNotTypeKeepsTheErrorOfTheCore(): void
    {
        [$errors, $stored] = $this->save($this->plugin(false), $this->author(null), ['orcid' => self::ORCID], self::CORE_ERROR);
        $this->assertSame(self::CORE_ERROR, $errors);
        $this->assertNull($stored);
    }

    public function testWhoMayTypeStoresAnUnauthenticatedId(): void
    {
        $current = $this->author(null);
        [$errors, $stored] = $this->save($this->plugin(true), $current, ['orcid' => '0000-0002-1825-0097'], self::CORE_ERROR);
        $this->assertSame([], $errors);
        $this->assertSame(self::ORCID, $stored);
        $this->assertFalse($current->hasVerifiedOrcid());
    }

    public function testAnInvalidIdIsRefusedAndNothingIsStored(): void
    {
        $plugin = $this->plugin(true);
        $current = $this->author(null);
        $errors = self::CORE_ERROR;
        $plugin->allowManualOrcid('Author::validate', [&$errors, $current, ['orcid' => '0000-0002-1825-0098']]);
        $this->assertArrayHasKey('orcid', $errors);
        $this->assertNotSame(self::CORE_ERROR, $errors);

        // Even a save that ignored the error has nothing to put back.
        $new = clone $current;
        $plugin->applyOrcidOnEdit('Author::edit', [$new, $current, []]);
        $this->assertNull($new->getData('orcid'));
    }

    public function testAnAuthenticatedIdIsNeverTypedOver(): void
    {
        foreach ([$this->author(self::OTHER, true), $this->author(self::OTHER, false, 'token')] as $current) {
            [$errors, $stored] = $this->save($this->plugin(true), $current, ['orcid' => self::ORCID], self::CORE_ERROR);
            $this->assertSame(self::CORE_ERROR, $errors);
            $this->assertSame(self::OTHER, $stored);
        }

        // Nor when the author authenticated between the validation and the save.
        $plugin = $this->plugin(true);
        $errors = self::CORE_ERROR;
        $plugin->allowManualOrcid('Author::validate', [&$errors, $this->author(null), ['orcid' => self::ORCID]]);
        $current = $this->author(self::OTHER, true);
        $new = clone $current;
        $plugin->applyOrcidOnEdit('Author::edit', [$new, $current, []]);
        $this->assertSame(self::OTHER, $new->getData('orcid'));
    }

    public function testAnEmptyFieldNeverRemovesAnId(): void
    {
        // The core sends null when nobody touched its field, and turns '' into null.
        foreach ([['orcid' => null], ['orcid' => ''], []] as $props) {
            foreach ([$this->author(self::OTHER, true), $this->author(self::OTHER)] as $current) {
                [$errors, $stored] = $this->save($this->plugin(true), $current, $props, []);
                $this->assertSame([], $errors);
                $this->assertSame(self::OTHER, $stored);
            }
        }
    }

    public function testTypingAnotherIdDropsTheAuthenticationOfTheOldOne(): void
    {
        // With OAuth off again: the iD typed is not the one the author signed in with.
        $plugin = new class () extends OrcidManualEntryPlugin {
            protected function orcidOAuthActive(): bool
            {
                return false;
            }

            public function currentFlag(string $name): bool
            {
                return false;
            }
        };
        foreach ([self::ORCID => false, self::OTHER => true] as $typed => $authenticated) {
            $errors = self::CORE_ERROR;
            $current = $this->author(self::OTHER, true, 'token');
            $plugin->allowManualOrcid('Author::validate', [&$errors, $current, ['orcid' => $typed]]);
            $new = clone $current;
            $plugin->applyOrcidOnEdit('Author::edit', [$new, $current, []]);
            $this->assertSame([], $errors);
            $this->assertSame($typed, $new->getData('orcid'));
            $this->assertSame($authenticated, OrcidManualEntryPlugin::isAuthenticated($new));
        }
    }

    public function testTheFieldOfTheCoreIsKeptAndOnlyItsComponentChanges(): void
    {
        foreach ([true, false] as $canType) {
            $form = new class () extends ContributorForm {
                public function __construct()
                {
                    $this->addField(new FieldOrcid('orcid', ['label' => 'ORCID']));
                }
            };
            $this->plugin($canType)->addOrcidField('Form::config::before', $form);
            $field = $form->getField('orcid');
            $this->assertTrue($field instanceof FieldOrcid);
            $this->assertCount(1, $form->fields);
            $this->assertSame($canType ? OrcidManualEntryPlugin::FIELD_COMPONENT_WITH_OAUTH : 'field-orcid', $field->component);
        }

        $script = (string) file_get_contents(dirname(__DIR__) . '/js/orcidManualEntry.js');
        $this->assertStringContainsString("registerComponent('" . OrcidManualEntryPlugin::FIELD_COMPONENT_WITH_OAUTH . "'", $script);
    }
}
