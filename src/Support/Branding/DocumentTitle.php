<?php

namespace Feeder\Core\Support\Branding;

final class DocumentTitle
{
    /**
     * @var array<string, string>
     */
    private const ROUTE_TITLES = [
        'dashboard' => 'Dashboard',
        'cca.dashboard' => 'Call Center Dashboard',
        'portal.no-access' => 'No Access',
        'login' => 'Sign In',
        'password.request' => 'Forgot Password',
        'password.reset.verify' => 'Verify Reset Code',
        'password.reset.form' => 'Reset Password',
        'supplier.registration.create' => 'Supplier Registration',
        'reseller.registration.create' => 'Reseller Registration',
        'profile.edit' => 'Profile',
        'finance.overview' => 'Finance Overview',
        'reports.delivery-services' => 'Delivery Services Report',
        'orders.index' => 'Orders',
        'orders.create' => 'Create Order',
        'orders.show' => 'Order Details',
        'orders.ui.new' => 'New Orders',
        'orders.ui.fresh' => 'Fresh Orders',
        'orders.ui.out-of-stock' => 'Out of Stock Orders',
        'orders.ui.exchange' => 'Exchange Orders',
        'orders.ui.print' => 'Print Orders',
        'orders.ui.packaging' => 'Packing Orders',
        'orders.ui.dispatch' => 'Dispatch Orders',
        'orders.ui.completed' => 'Completed Orders',
        'orders.ui.archived' => 'Archived Orders',
        'orders.ui.dispatch-summary' => 'Dispatch Summary',
        'orders.ui.order-payments' => 'Order Payments',
        'orders.payment-reviews.index' => 'Payment Reviews',
        'orders.payment-reviews.show' => 'Payment Review',
        'products' => 'Products',
        'products.index' => 'Products',
        'products.list' => 'Products',
        'products.create' => 'Create Product',
        'products.show' => 'Product Details',
        'products.edit' => 'Edit Product',
        'products.approvals.index' => 'Product Approvals',
        'products.approvals.show' => 'Product Approval',
        'product-categories.index' => 'Product Categories',
        'stock.index' => 'Stock',
        'grns.index' => 'Goods Received Notes',
        'grns.create' => 'Create GRN',
        'grns.show' => 'GRN Details',
        'grns.edit' => 'Edit GRN',
        'resellers.index' => 'Resellers',
        'resellers.show' => 'Reseller Profile',
        'suppliers.index' => 'Suppliers',
        'suppliers.show' => 'Supplier Profile',
        'suppliers.courier-accounts.create' => 'Add Courier Account',
        'suppliers.courier-accounts.edit' => 'Edit Courier Account',
        'settings.financial' => 'Financial Settings',
        'expenses.index' => 'Expenses',
        'expenses.create' => 'Create Expense',
        'expenses.show' => 'Expense Details',
        'notifications.index' => 'Notifications',
        'notifications.create' => 'Create Notification',
        'notifications.show' => 'Notification Details',
        'notifications.edit' => 'Edit Notification',
        'notifications.inbox.index' => 'Notifications',
        'notifications.inbox.show' => 'Notification Details',
        'meetings.index' => 'Meetings',
        'meetings.create' => 'Create Meeting',
        'meetings.show' => 'Meeting Details',
        'meetings.edit' => 'Edit Meeting',
        'meetings.check-in' => 'Meeting Check-In',
        'meetings.compliance' => 'Meeting Compliance',
        'meetings.qr.download' => 'Download Meeting QR',
        'settlements.suppliers' => 'Supplier Settlements',
        'settlements.suppliers.batches' => 'Supplier Settlement Batches',
        'settlements.suppliers.daily-generation' => 'Supplier Daily Settlement',
        'settlements.suppliers.batches.show' => 'Supplier Settlement Batch',
        'settlements.suppliers.batches.suppliers.show' => 'Supplier Settlement Details',
        'settlements.suppliers.bank-accounts' => 'Supplier Bank Accounts',
        'settlements.suppliers.bank-exports' => 'Supplier Bank Exports',
        'settlements.suppliers.bank-exports.show' => 'Supplier Bank Export',
        'settlements.suppliers.payments' => 'Supplier Settlement Payments',
        'settlements.suppliers.payments.show' => 'Supplier Settlement Payment',
        'settlements.resellers' => 'Reseller Settlements',
        'settlements.resellers.batches' => 'Reseller Settlement Batches',
        'settlements.resellers.daily-generation' => 'Reseller Daily Settlement',
        'settlements.resellers.batches.show' => 'Reseller Settlement Batch',
        'settlements.resellers.batches.invoices.show' => 'Reseller Settlement Invoice',
        'settlements.resellers.payments' => 'Reseller Settlement Payments',
        'settlements.resellers.payments.show' => 'Reseller Settlement Payment',
        'settlements.resellers.plus-report' => 'Reseller Plus Report',
        'settlements.resellers.minus-report' => 'Reseller Minus Report',
        'settlements.introducer-bonus' => 'Introducer Bonus',
        'settlements.introducer-bonus.batches' => 'Introducer Bonus Batches',
        'settlements.introducer-bonus.resellers.show' => 'Introducer Bonus Details',
        'settlements.introducer-bonus.monthly-generation' => 'Introducer Bonus Generation',
        'settlements.introducer-bonus.batches.show' => 'Introducer Bonus Batch',
        'settlements.invoices.index' => 'Settlement Invoices',
        'settlements.invoices.show' => 'Settlement Invoice',
        'ui.employees.index' => 'Employees',
        'ui.employees.create' => 'Create Employee',
        'ui.employees.show' => 'Employee Details',
        'ui.employees.edit' => 'Edit Employee',
        'ui.courier-users.index' => 'Courier Users',
        'ui.courier-users.create' => 'Create Courier User',
        'ui.courier-users.edit' => 'Edit Courier User',
        'ui.call-center.agents.index' => 'Call Center Agents',
        'ui.call-center.agents.create' => 'Create Call Center Agent',
        'ui.call-center.agents.show' => 'Call Center Agent',
        'ui.call-center.agents.edit' => 'Edit Call Center Agent',
        'courier-tickets.index' => 'Courier Tickets',
        'courier-tickets.show' => 'Courier Ticket',
        'order-follow-ups.index' => 'Order Follow-Ups',
        'order-follow-ups.create' => 'Create Order Follow-Up',
        'order-follow-ups.show' => 'Order Follow-Up',
        'team.structure' => 'Team Structure',
        'compliance.show' => 'Monthly Order Target',
        'payments.courier.update' => 'Courier Payments',
        'storefront.home' => 'Storefront',
        'storefront.product.show' => 'Product',
    ];

    /**
     * @var array<string, string>
     */
    private const TOKEN_LABELS = [
        'cca' => 'Call Center',
        'grn' => 'GRN',
        'grns' => 'GRNs',
        'qr' => 'QR',
    ];

    public static function make(?string $pageTitle, string $portalName, ?string $routeName = null): string
    {
        $portalName = trim($portalName);
        $page = self::normalizePageTitle($pageTitle, $portalName);

        if ($page === '') {
            $page = self::fromRoute($routeName ?? self::currentRouteName());
        }

        if ($page === '' || strcasecmp($page, $portalName) === 0) {
            return $portalName !== '' ? $portalName : 'Feeder';
        }

        return $page.' | '.$portalName;
    }

    public static function fromRoute(?string $routeName): string
    {
        $routeName = trim((string) $routeName);

        if ($routeName === '') {
            return 'Dashboard';
        }

        if (isset(self::ROUTE_TITLES[$routeName])) {
            return self::ROUTE_TITLES[$routeName];
        }

        return self::humanizeRoute($routeName);
    }

    private static function currentRouteName(): ?string
    {
        if (! function_exists('request')) {
            return null;
        }

        $route = request()->route();

        return $route?->getName();
    }

    private static function normalizePageTitle(?string $pageTitle, string $portalName): string
    {
        $page = trim(html_entity_decode(strip_tags((string) $pageTitle), ENT_QUOTES | ENT_HTML5, 'UTF-8'));

        if ($page === '') {
            return '';
        }

        $suffixes = array_filter([
            $portalName,
            'Feeder',
            'FEEDER',
            'Laravel',
        ]);

        foreach ($suffixes as $suffix) {
            $quoted = preg_quote($suffix, '/');
            $page = preg_replace('/\s*[|\-–·]\s*'.$quoted.'\s*$/iu', '', $page) ?? $page;
            $page = preg_replace('/^'.$quoted.'\s*[|\-–·]\s*/iu', '', $page) ?? $page;
        }

        return trim($page);
    }

    private static function humanizeRoute(string $routeName): string
    {
        $parts = array_values(array_filter(
            explode('.', $routeName),
            static fn (string $part): bool => $part !== '' && $part !== 'ui'
        ));

        if ($parts === []) {
            return 'Dashboard';
        }

        $action = null;
        $last = $parts[array_key_last($parts)];

        if (in_array($last, ['index', 'list', 'show', 'create', 'edit'], true)) {
            $action = $last;
            array_pop($parts);
        }

        $labels = array_map(static function (string $part): string {
            $normalized = str_replace(['-', '_'], ' ', $part);

            return self::TOKEN_LABELS[$part] ?? ucwords($normalized);
        }, $parts);

        $base = trim(implode(' ', $labels));

        if ($base === '') {
            $base = 'Dashboard';
        }

        return match ($action) {
            'create' => 'Create '.$base,
            'edit' => 'Edit '.$base,
            'show' => str_ends_with($base, 'Details') ? $base : $base.' Details',
            default => $base,
        };
    }
}
