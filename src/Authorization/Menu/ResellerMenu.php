<?php

namespace Feeder\Core\Authorization\Menu;

use Feeder\Core\Enums\CourierTicketStatus;
use Feeder\Core\Models\CourierTicket;
use Feeder\Core\Models\User;
use Feeder\Core\Services\Notification\NotificationInboxService;
use Feeder\Core\Services\Order\CallCenterAgentEligibilityService;
use Illuminate\Validation\ValidationException;

class ResellerMenu
{
    private static function isCallCenterAgent(mixed $user): bool
    {
        if (! $user instanceof User || (int) $user->company_id <= 0) {
            return false;
        }

        return app(CallCenterAgentEligibilityService::class)
            ->isEligible($user, (int) $user->company_id);
    }

    public static function build(): Menu
    {
        $menu = new Menu();

        /*
        |--------------------------------------------------------------------------
        | MAIN
        |--------------------------------------------------------------------------
        */

        $menu->addSection(
            MenuSection::make('MAIN')
                ->addItem(
                    MenuItem::make('Dashboard')
                        ->icon('dashboard')
                        ->route('dashboard')
                        ->permission('dashboard.view')
                        ->visible(static fn ($user): bool => ! self::isCallCenterAgent($user))
                )
                ->addItem(
                    MenuItem::make('Dashboard')
                        ->icon('dashboard')
                        ->route('cca.dashboard')
                        ->visible(static fn ($user): bool => self::isCallCenterAgent($user))
                )
        );

        /*
        |--------------------------------------------------------------------------
        | ORDERS
        |--------------------------------------------------------------------------
        */

        $menu->addSection(
            MenuSection::make('ORDERS')
                // Title "Orders" is replaced in the reseller layout by ui-sidebar-orders:
                // New Orders, Active Orders, Complete Orders.
                ->addItem(
                    MenuItem::make('Orders')
                        ->icon('shopping_cart')
                        ->permission('orders.view')
                        ->children([
                            MenuItem::make('New Orders')
                                ->permission('orders.view')
                                ->children([
                                    MenuItem::make('Create Order')
                                        ->route('orders.create')
                                        ->permission('orders.create'),

                                    MenuItem::make('Import Orders')
                                        ->route('orders.index')
                                        ->permission('orders.create'),
                                ]),

                            MenuItem::make('Active Orders')
                                ->permission('orders.view')
                                ->children([
                                    MenuItem::make('Call Center Orders')
                                        ->route('orders.index')
                                        ->permission('orders.view'),

                                    MenuItem::make('Ongoing Orders')
                                        ->route('orders.index')
                                        ->permission('orders.view'),
                                ]),

                            MenuItem::make('Complete Orders')
                                ->permission('orders.view')
                                ->children([
                                    MenuItem::make('Completed Orders')
                                        ->route('orders.index')
                                        ->permission('orders.view'),

                                    MenuItem::make('Achieved Orders')
                                        ->route('orders.index')
                                        ->permission('orders.view'),
                                ]),
                        ])
                )
                ->addItem(
                    MenuItem::make('Order Search')
                        ->icon('manage_search')
                        ->route('orders.search')
                        ->permission('orders.view')
                )
                ->addItem(
                    MenuItem::make('Order Follow-ups')
                        ->icon('support_agent')
                        ->route('order-follow-ups.index')
                        ->permission('courier_tickets.view')
                        ->badge(function ($user) {
                            if ($user === null || (int) $user->company_id <= 0) {
                                return null;
                            }

                            $count = CourierTicket::query()
                                ->forResellerCompany((int) $user->company_id)
                                ->where('status', CourierTicketStatus::AWAITING_RESELLER->value)
                                ->count();

                            return $count > 0 ? $count : null;
                        })
                )
        );

        /*
        |--------------------------------------------------------------------------
        | PRODUCTS
        |--------------------------------------------------------------------------
        */

        $menu->addSection(
            MenuSection::make('PRODUCTS')
                ->addItem(
                    MenuItem::make('Products')
                        ->icon('inventory_2')
                        ->route('products.index')
                        ->permission('products.view')
                )
        );

        /*
        |--------------------------------------------------------------------------
        | UPDATES
        |--------------------------------------------------------------------------
        */

        $menu->addSection(
            MenuSection::make('UPDATES')
                ->addItem(
                    MenuItem::make('Notifications')
                        ->icon('notifications')
                        ->route('notifications.index')
                        ->permission(NotificationInboxService::PERMISSION_VIEW)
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
                    MenuItem::make('Meetings')
                        ->icon('event')
                        ->route('meetings.index')
                        ->permission('meetings.view')
                        ->badge(function ($user) {
                            if ($user === null || (int) $user->company_id <= 0) {
                                return null;
                            }

                            try {
                                $count = app(NotificationInboxService::class)->unreadMeetingCountFor($user);
                            } catch (ValidationException) {
                                return null;
                            }

                            return $count > 0 ? $count : null;
                        })
                )
        );

        /*
        |--------------------------------------------------------------------------
        | TEAM
        |--------------------------------------------------------------------------
        */

        $menu->addSection(
            MenuSection::make('TEAM')
                ->addItem(
                    MenuItem::make('Team Tree')
                        ->icon('groups')
                        ->route('team.structure')
                        ->permission('team.structure.view')
                )
        );

        /*
        |--------------------------------------------------------------------------
        | PROFILES
        |--------------------------------------------------------------------------
        */

        $menu->addSection(
            MenuSection::make('PROFILES')
                ->addItem(
                    MenuItem::make('Call Center Agents')
                        ->icon('headset_mic')
                        ->route('ui.call-center.agents.index')
                        ->permission('call_center.agents.view')
                )
        );

        /*
        |--------------------------------------------------------------------------
        | OVERVIEW
        | Customers / Reports menu entries remain omitted until implemented.
        | Financial Overview and Settlement Invoices show this reseller's own records.
        |--------------------------------------------------------------------------
        */

        $menu->addSection(
            MenuSection::make('OVERVIEW')
                ->addItem(
                    MenuItem::make('Financial Overview')
                        ->icon('monitoring')
                        ->route('finance.overview')
                        ->permission('dashboard.view')
                        ->visible(static fn ($user): bool => ! self::isCallCenterAgent($user))
                )
                ->addItem(
                    MenuItem::make('Settlement Invoices')
                        ->icon('receipt_long')
                        ->route('settlements.invoices.index')
                        ->permission('dashboard.view')
                        ->visible(static fn ($user): bool => ! self::isCallCenterAgent($user))
                )
        );

        /*
        |--------------------------------------------------------------------------
        | ACCOUNT
        |--------------------------------------------------------------------------
        */

        $menu->addSection(
            MenuSection::make('ACCOUNT')
                ->addItem(
                    MenuItem::make('My Profile')
                        ->icon('account_circle')
                        ->route('profile.edit')
                )
                ->addItem(
                    MenuItem::make('BizBot Integration')
                        ->icon('hub')
                        ->route('integrations.bizbot.show')
                        ->visible(static fn ($user): bool => ! self::isCallCenterAgent($user))
                )
        );

        return $menu;
    }
}
