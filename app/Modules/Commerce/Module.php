<?php

namespace App\Modules\Commerce;

use App\Modules\Commerce\Models\Product;
use App\Modules\Commerce\Policies\CommercePolicy;
use App\Modules\Shared\Support\BasePanelModule;
use App\Modules\Shared\Support\NavigationBuilder;

class Module extends BasePanelModule
{
    public function id(): string
    {
        return 'commerce';
    }

    public function permissions(): array
    {
        return ['web' => [
            'commerce.orders.view' => 'View orders',
            'commerce.orders.create' => 'Create orders',
            'commerce.orders.update' => 'Update order status, quotes and packing',
            'commerce.orders.summary.view' => 'View order summary and pricing',
            'commerce.orders.customer.view' => 'View order customer details',
            'commerce.orders.customer.edit' => 'Edit order customer details',
            'commerce.orders.payments.view' => 'View order payments and proof',
            'commerce.orders.payments.manage' => 'Record order payments',
            'commerce.orders.settings' => 'Manage order and payment settings',
            'commerce.invoices.view' => 'View custom invoices and invoice requests',
            'commerce.invoices.manage' => 'Create, send and update custom invoices',
            'commerce.products.view' => 'View products and catalog data',
            'commerce.products.manage' => 'Manage products, categories and brands',
            'commerce.catalog.manage' => 'Manage Meta catalog and product messaging',
            'commerce.pos.use' => 'Use POS',
            'commerce.customers.view' => 'View store customers',
            'commerce.customers.manage' => 'Manage store customers',
            'commerce.customers.login' => 'Log in to the store as a customer',
            'commerce.live-sales.view' => 'View live visitors, their carts and the live sales dashboard',
            'commerce.live-sales.manage' => 'Chat with, call and send cart offers or order summaries to live visitors',
            'commerce.storefront.settings' => 'Manage storefront settings',
            'commerce.storefront.pages' => 'Manage storefront pages and content',
            'commerce.storefront.marketing' => 'Manage sliders, menus and coupons',
            'commerce.storefront.domains' => 'Manage storefront domains',
            'commerce.storefront.reviews' => 'Moderate product reviews',
            'commerce.storefront.credentials' => 'Manage storefront credentials',
            'commerce.referrals.view' => 'View referrals',
            'commerce.referrals.manage' => 'Manage referrals',
            'commerce.badges.view' => 'View customer badges',
            'commerce.badges.manage' => 'Manage customer badges and their benefits',
            'commerce.trend-lab.view' => 'View Trend Lab ideas and demand',
            'commerce.trend-lab.manage' => 'Approve Trend Lab ideas and update their progress',
            'commerce.refunds.view' => 'View refund requests',
            'commerce.refunds.manage' => 'Decide and complete refund requests',
            'commerce.pack-templates.manage' => 'Manage pack templates',
        ]];
    }

    public function policies(): array
    {
        return [Product::class => CommercePolicy::class];
    }

    public function userNavigation(NavigationBuilder $navigation): void
    {
        $navigation->group('Sales')->item('Commerce', 'user.commerce.*', 'shopping-bag', 'commerce.orders.view|commerce.products.view|commerce.customers.view|commerce.live-sales.view|commerce.pos.use|commerce.storefront.settings', 38, [
            ['label' => 'Products', 'route' => 'user.commerce.products.index'],
            ['label' => 'Country Prices', 'route' => 'user.commerce.country-prices.index', 'permission' => 'commerce.products.view'],
            ['label' => 'Smart Fit', 'route' => 'user.commerce.smart-fit.index', 'permission' => 'commerce.products.view'],
            ['label' => 'Inventory', 'route' => 'user.commerce.inventory.index'],
            ['label' => 'POS', 'route' => 'user.commerce.pos.index'],
            ['label' => 'Orders', 'route' => 'user.commerce.orders.index'],
            ['label' => 'Custom Orders', 'route' => 'user.commerce.pack-templates.index'],
            ['label' => 'Invoices', 'route' => 'user.commerce.custom-invoices.index'],
            ['label' => 'Customers', 'route' => 'user.commerce.customers.index'],
            ['label' => 'Keep Customers', 'route' => 'user.commerce.customers.retention', 'permission' => 'commerce.customers.view'],
            ['label' => 'Carts', 'route' => 'user.commerce.carts.index'],
            ['label' => 'Live Chat', 'route' => 'user.commerce.live-chat.index', 'permission' => 'commerce.live-sales.view'],
            ['label' => 'Storefront', 'route' => 'user.commerce.storefront.index'],
            ['label' => 'Referrals', 'route' => 'user.commerce.referrals.index'],
            ['label' => 'Customer Badges', 'route' => 'user.commerce.badges.index', 'permission' => 'commerce.badges.view'],
            ['label' => 'Trend Lab', 'route' => 'user.commerce.trend-lab.index', 'permission' => 'commerce.trend-lab.view'],
            ['label' => 'Meta Catalog', 'route' => 'user.commerce.catalog'],
            ['label' => 'Shipping', 'route' => 'user.shipping.*'],
        ]);
    }
}
