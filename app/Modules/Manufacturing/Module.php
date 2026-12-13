<?php

namespace App\Modules\Manufacturing;

use App\Modules\Shared\Support\BasePanelModule;
use App\Modules\Shared\Support\NavigationBuilder;

class Module extends BasePanelModule
{
    public function id(): string
    {
        return 'manufacturing';
    }

    public function permissions(): array
    {
        return ['web' => [
            'manufacturing.inquiries.view' => 'View custom manufacturing inquiries assigned to them',
            'manufacturing.inquiries.view_all' => 'View every custom manufacturing inquiry',
            'manufacturing.inquiries.manage' => 'Update inquiry status and files',
            'manufacturing.inquiries.assign' => 'Assign inquiries to merchandisers',
            'manufacturing.costing.view' => 'View confidential production costing and margins',
            'manufacturing.costing.manage' => 'Create production costings',
            'manufacturing.quotations.manage' => 'Create and send customer quotations',
            'manufacturing.settings.manage' => 'Manage custom manufacturing settings and product types',
            'manufacturing.samples.manage' => 'Price, dispatch and cancel samples',
            'manufacturing.payments.manage' => 'Confirm, reject and record manufacturing payments',
            'manufacturing.production.manage' => 'Update production stages, photos and shipments',
            'manufacturing.messages.reply' => 'Message customers about their manufacturing orders',
            'manufacturing.reports.view' => 'View manufacturing reports and export them (revenue versus cost also needs costing access)',
        ]];
    }

    public function userNavigation(NavigationBuilder $navigation): void
    {
        $navigation->group('Sales')->item('Manufacturing', 'user.manufacturing.*', 'factory', 'manufacturing.inquiries.view|manufacturing.inquiries.view_all|manufacturing.settings.manage|manufacturing.reports.view', 39, [
            ['label' => 'Dashboard', 'route' => 'user.manufacturing.dashboard'],
            ['label' => 'Inquiries', 'route' => 'user.manufacturing.inquiries.index'],
            ['label' => 'Orders & production', 'route' => 'user.manufacturing.orders.index'],
            ['label' => 'Reports', 'route' => 'user.manufacturing.reports.index', 'permission' => 'manufacturing.reports.view'],
            ['label' => 'Factory & gallery', 'route' => 'user.manufacturing.factory.edit', 'permission' => 'manufacturing.settings.manage'],
            ['label' => 'Settings', 'route' => 'user.manufacturing.settings.edit'],
        ]);
    }
}
