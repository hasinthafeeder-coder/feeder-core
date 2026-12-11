<?php

namespace Feeder\Core\Authorization\Menu;

use Feeder\Core\Enums\CourierTicketStatus;
use Feeder\Core\Enums\ProductApprovalStatus;
use Feeder\Core\Models\CourierTicket;
use Feeder\Core\Models\Product;

class AdminMenu
{
    public static function build(): Menu
    {
        $menu = new Menu();

        $menu->addSection(
            MenuSection::make('MAIN')
                ->addItem(
                    MenuItem::make('Dashboard')
                        ->icon('dashboard')
                        ->route('dashboard')
                        ->permission('dashboard.view')
                )
        );

        $menu->addSection(
            MenuSection::make('OVERVIEW')
                ->addItem(
                    MenuItem::make('Financial Overview')
                        ->icon('monitoring')
                        ->route('finance.overview')
                        ->permission('finance.overview.view')
                )
                ->addItem(
                    MenuItem::make('Team Structure Overview')
                        ->icon('groups')
                        ->route('team.structure')
                        ->permission('team.structure.view')
                )
        );

        $menu->addSection(
            MenuSection::make('PRODUCTS')
                ->addItem(
                    MenuItem::make('Product Management')
                        ->icon('inventory_2')
                        ->permission('products.view')
                        ->children([
                            MenuItem::make('Manage Products')
                                ->route('products.index')
                                ->permission('products.view'),

                            MenuItem::make('Product Approvals')
                                ->route('products.approvals.index')
                                ->permission('products.review')
                                ->badge(function () {
                                    return Product::query()
                                        ->where('approval_status', ProductApprovalStatus::PENDING_REVIEW)
                                        ->count();
                                }),
                        ])
                )
                ->addItem(
                    MenuItem::make('Product Categories')
                        ->icon('category')
                        ->route('product-categories.index')
                        ->permission('product_categories.view')
                )
                ->addItem(
                    MenuItem::make('Stock')
                        ->icon('warehouse')
                        ->route('stock.index')
                        ->permission('stock.view')
                )
        );

        $menu->addSection(
            MenuSection::make('ORDERS')
                ->addItem(
                    MenuItem::make('Order Management')
                        ->icon('shopping_cart')
                        ->permission('orders.view')
                        ->children([
                            MenuItem::make('All Orders')
                                ->route('orders.index')
                                ->permission('orders.view'),

                            MenuItem::make('Review Bank Transfers')
                                ->route('orders.payment-reviews.index')
                                ->permission('orders.payment.review'),
                        ])
                )
                ->addItem(
                    MenuItem::make('Courier Tickets')
                        ->icon('support_agent')
                        ->route('courier-tickets.index')
                        ->visible(fn ($user): bool => $user !== null
                            && ($user->hasPermission('courier_tickets.view') || $user->hasPermission('courier_tickets.admin.view')))
                        ->badge(function ($user) {
                            if ($user === null) {
                                return null;
                            }

                            $query = CourierTicket::query()->active();
                            if ($user->isCourierUser()) {
                                $serviceId = $user->assignedCourierServiceId();
                                if ($serviceId === null) {
                                    return null;
                                }
                                $query->forCourierService($serviceId);
                            } elseif (! $user->hasPermission('courier_tickets.admin.view')) {
                                return null;
                            }

                            $count = $query->count();

                            return $count > 0 ? $count : null;
                        })
                )
        );

        $menu->addSection(
            MenuSection::make('PAYMENTS')
                ->addItem(
                    MenuItem::make('Courier Payment Update')
                        ->icon('payments')
                        ->route('payments.courier.update')
                        ->permission('orders.view')
                )
        );

        $menu->addSection(
            MenuSection::make('SETTLEMENTS')
                ->addItem(
                    MenuItem::make('Supplier Settlement')
                        ->icon('account_balance_wallet')
                        ->route('settlements.suppliers')
                        ->permission('settlements.suppliers.view')
                        ->children([
                            MenuItem::make('Payment Batches')
                                ->route('settlements.suppliers.batches')
                                ->permission('settlements.suppliers.view'),

                            MenuItem::make('Supplier Payments')
                                ->route('settlements.suppliers.payments')
                                ->permission('settlements.suppliers.view'),
                        ])
                )
                ->addItem(
                    MenuItem::make('Reseller Settlement')
                        ->icon('handshake')
                        ->route('settlements.resellers.batches')
                        ->permission('settlements.resellers.view')
                        ->children([
                            MenuItem::make('Payment Batches')
                                ->route('settlements.resellers.batches')
                                ->permission('settlements.resellers.view'),

                            MenuItem::make('Plus Report')
                                ->route('settlements.resellers.plus-report')
                                ->permission('settlements.resellers.view'),

                            MenuItem::make('Minus Report')
                                ->route('settlements.resellers.minus-report')
                                ->permission('settlements.resellers.payments.view'),
                        ])
                )
                ->addItem(
                    MenuItem::make('Introducer Bonus')
                        ->icon('redeem')
                        ->route('settlements.introducer-bonus.batches')
                        ->permission('settlements.introducer_bonus.view')
                        ->children([
                            MenuItem::make('Bonus Generations')
                                ->route('settlements.introducer-bonus.monthly-generation')
                                ->permission('settlements.introducer_bonus.generate')
                                ->visible(fn ($user): bool => $user->hasPermission('settlements.introducer_bonus.view')
                                    && $user->hasPermission('settlements.introducer_bonus.generate')),

                            MenuItem::make('Bonus Settlements')
                                ->route('settlements.introducer-bonus.batches')
                                ->permission('settlements.introducer_bonus.view'),
                        ])
                )
        );

        $menu->addSection(
            MenuSection::make('ANNOUNCEMENTS')
                ->addItem(
                    MenuItem::make('Notifications')
                        ->icon('notifications')
                        ->route('notifications.index')
                        ->permission('notifications.view')
                )
                ->addItem(
                    MenuItem::make('Reseller Meetings')
                        ->icon('event')
                        ->route('meetings.index')
                        ->permission('meetings.view')
                )
        );

        $menu->addSection(
            MenuSection::make('ACCOUNTS')
                ->addItem(
                    MenuItem::make('Manage Profiles')
                        ->icon('manage_accounts')
                        ->permission('profiles.manage')
                        ->children([
                            MenuItem::make('Supplier Profile Manage')
                                ->route('suppliers.index')
                                ->permission('suppliers.view'),

                            MenuItem::make('Reseller Profile Manage')
                                ->route('resellers.index')
                                ->permission('resellers.view'),
                        ])
                )
                ->addItem(
                    MenuItem::make('Employees')
                        ->icon('badge')
                        ->route('ui.employees.index')
                        ->permission('employees.view')
                )
                ->addItem(
                    MenuItem::make('Courier Management')
                        ->icon('local_shipping')
                        ->route('ui.courier-users.index')
                        ->permission('courier_users.view')
                )
        );

        $menu->addSection(
            MenuSection::make('REPORTS')
                ->addItem(
                    MenuItem::make('Report & Analytics')
                        ->icon('bar_chart')
                        ->permission('reports.view')
                        ->children([
                            MenuItem::make('Delivery Services Report')
                                ->route('reports.delivery-services')
                                ->permission('reports.delivery-services'),

                            MenuItem::make('Supplier Reports')
                                ->route('reports.suppliers')
                                ->permission('reports.suppliers'),

                            MenuItem::make('Reseller Reports')
                                ->route('reports.resellers')
                                ->permission('reports.resellers'),

                            MenuItem::make('Feeder Earning Report')
                                ->route('reports.feeder-earnings')
                                ->permission('reports.feeder-earnings'),
                        ])
                )
        );

        $menu->addSection(
            MenuSection::make('SETTINGS')
                ->addItem(
                    MenuItem::make('Financial Settings')
                        ->icon('account_balance')
                        ->route('settings.financial')
                        ->permission('settings.view')
                )
        );

        return $menu;
    }
}
