<?php

namespace Tests\Feature\ClientArea;

use PanelAlpha\ClientArea\Contracts\LicenceType;
use PanelAlpha\ClientArea\Support\LicenceTypeName;
use PHPUnit\Framework\TestCase;

/**
 * The panel reads licence types as edition names; an older answer's numbered type
 * maps to the name the licence server gives it.
 */
final class LicenceTypeNameTest extends TestCase
{
    public function test_edition_names_pass_through(): void
    {
        foreach (LicenceType::ALL as $name) {
            $this->assertSame($name, LicenceTypeName::normalize($name));
        }
        $this->assertSame(LicenceType::PRO, LicenceTypeName::normalize(' Single-Server-Pro '));
    }

    public function test_numbered_and_legacy_types_map_to_their_names(): void
    {
        $this->assertSame(LicenceType::COMMUNITY, LicenceTypeName::normalize('single-server-1'));
        $this->assertSame(LicenceType::PRO, LicenceTypeName::normalize('single-server-2'));
        $this->assertSame(LicenceType::BUSINESS, LicenceTypeName::normalize('single-server-3'));
        $this->assertSame(LicenceType::MULTI_SERVER_BUSINESS, LicenceTypeName::normalize('multi-server'));
        $this->assertSame(LicenceType::MULTI_SERVER_BUSINESS, LicenceTypeName::normalize('standard'));
    }

    public function test_the_free_licence_is_community_by_either_name(): void
    {
        $this->assertTrue(LicenceTypeName::isCommunity('single-server-community'));
        $this->assertTrue(LicenceTypeName::isCommunity('single-server-1'));
        $this->assertFalse(LicenceTypeName::isCommunity('single-server-pro'));
        $this->assertFalse(LicenceTypeName::isCommunity(null));
    }

    public function test_anything_else_is_no_type(): void
    {
        foreach ([null, '', 'single-server-9', 'pro', 'multi', 'community'] as $type) {
            $this->assertNull(LicenceTypeName::normalize($type), var_export($type, true));
        }
    }
}
