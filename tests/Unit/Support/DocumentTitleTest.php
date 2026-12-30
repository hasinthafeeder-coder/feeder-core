<?php

namespace Tests\Unit\Support;

use Feeder\Core\Support\Branding\DocumentTitle;
use Feeder\Core\Support\Branding\PortalBrand;
use PHPUnit\Framework\TestCase;

class DocumentTitleTest extends TestCase
{
    public function test_it_builds_portal_branded_titles_from_route_names(): void
    {
        $this->assertSame(
            'Dashboard | Feeder Admin',
            DocumentTitle::make('', PortalBrand::ADMIN, 'dashboard')
        );

        $this->assertSame(
            'Orders | Feeder Reseller',
            DocumentTitle::make(null, PortalBrand::RESELLER, 'orders.index')
        );

        $this->assertSame(
            'Print Orders | Feeder Supplier',
            DocumentTitle::make('  ', PortalBrand::SUPPLIER, 'orders.ui.print')
        );
    }

    public function test_it_preserves_page_specific_titles_without_duplicating_the_portal_name(): void
    {
        $this->assertSame(
            'Orders | Feeder Admin',
            DocumentTitle::make('Orders', PortalBrand::ADMIN, 'dashboard')
        );

        $this->assertSame(
            'Orders | Feeder Admin',
            DocumentTitle::make('Orders | Feeder Admin', PortalBrand::ADMIN, 'dashboard')
        );

        $this->assertSame(
            'Sign In | Feeder Supplier',
            DocumentTitle::make('Sign In', PortalBrand::SUPPLIER, 'login')
        );
    }

    public function test_it_humanizes_unmapped_route_names(): void
    {
        $this->assertSame('Create Widgets', DocumentTitle::fromRoute('widgets.create'));
        $this->assertSame('Inventory Details', DocumentTitle::fromRoute('inventory.show'));
    }
}
