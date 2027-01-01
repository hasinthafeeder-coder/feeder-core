<?php

namespace Feeder\Core\Authorization\Menu;

use Feeder\Core\Services\Notification\NotificationInboxService;
use Illuminate\Validation\ValidationException;

class SupplierMenu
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
            MenuSection::make('PRODUCTS')
                ->addItem(
                    MenuItem::make('Products')
                        ->icon('inventory_2')
                        ->permission('products.view')
                        ->children([
                            MenuItem::make('Create Product')
                                ->route('products.create')
                                ->permission('products.create'),

                            MenuItem::make('All Products')
                                ->route('products.index')
                                ->permission('products.view'),
                        ])
                )
        );

        $menu->addSection(
            MenuSection::make('ORDERS')
                ->addItem(
                    MenuItem::make('New Orders')
                        ->icon('add_shopping_cart')
                        ->route('orders.ui.new')
                        ->permission('orders.view')
                )
                ->addItem(
                    MenuItem::make('Print Orders')
                        ->icon('print')
                        ->route('orders.ui.print')
                        ->permission('orders.view')
                )
                ->addItem(
                    MenuItem::make('Packing Orders')
                        ->icon('package_2')
                        ->route('orders.ui.packaging')
                        ->permission('orders.view')
                )
                ->addItem(
                    MenuItem::make('Dispatch Orders')
                        ->icon('local_shipping')
                        ->route('orders.ui.dispatch')
                        ->permission('orders.view')
                )
                ->addItem(
                    MenuItem::make('Completed Orders')
                        ->icon('task_alt')
                        ->permission('orders.view')
                        ->children([
                            MenuItem::make('Completed Orders')
                                ->route('orders.ui.completed')
                                ->permission('orders.view'),

                            MenuItem::make('Archived Orders')
                                ->route('orders.ui.archived')
                                ->permission('orders.view'),
                        ])
                )
                ->addItem(
                    MenuItem::make('Dispatch Summary')
                        ->icon('summarize')
                        ->route('orders.ui.dispatch-summary')
                        ->permission('orders.view')
                )
        );

        $menu->addSection(
            MenuSection::make('INVENTORY')
                ->addItem(
                    MenuItem::make('GRN')
                        ->icon('inventory')
                        ->permission('grns.view')
                        ->children([
                            MenuItem::make('Create GRN')
                                ->route('grns.create')
                                ->permission('grns.create')
                                ->visible(fn ($user) => $user?->company?->isOwnedBy($user) ?? false),

                            MenuItem::make('All GRNs')
                                ->route('grns.index')
                                ->permission('grns.view'),
                        ])
                )
                ->addItem(
                    MenuItem::make('Stock')
                        ->icon('warehouse')
                        ->route('stock.index')
                        ->permission('stock.view')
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
                    MenuItem::make('Employees')
                        ->icon('badge')
                        ->route('ui.employees.index')
                        ->permission('employees.view')
                )
                ->addItem(
                    MenuItem::make('Reorder Desk Users')
                        ->icon('manage_accounts')
                        ->route('reorder-desk-users.index')
                        ->permission('reorder-desk-users.view')
                )
                ->addItem(
                    MenuItem::make('Manufacturer Reorder Desk')
                        ->icon('replay')
                        ->route('reorder-desk.index')
                        ->permission('reorder-desk.view')
                )
        );

        $menu->addSection(
            MenuSection::make('NOTIFICATIONS')
                ->addItem(
                    MenuItem::make('Notification Inbox')
                        ->icon('notifications')
                        ->route('notifications.inbox.index')
                        ->permission('notifications.view')
                        ->badge(function ($user) {
                            if ($user === null || (int) $user->company_id <= 0) {
                                return null;
                            }

                            try {
                                $count = app(NotificationInboxService::class)->unreadCountFor($user);
                            } catch (ValidationException) {
                                return null;
                            }

                            return $count > 0 ? $count : null;
                        })
                )
                ->addItem(
                    MenuItem::make('Product Notifications')
                        ->icon('campaign')
                        ->route('notifications.index')
                        ->permission('notifications.view')
                )
        );

        return $menu;
    }
}
