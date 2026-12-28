<?php

namespace App\Services\Navigation;

use App\Models\User;
use App\Modules\Commerce\Services\StoreFeatures;
use App\Modules\MarketingChannels\Services\WorkspaceResolver;
use App\Modules\PlansSubscriptions\Services\PlanFeatureGate;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

class WorkspaceNavigationRegistry
{
    /**
     * Modules every plan includes; they cannot be switched off per plan.
     */
    public const ALWAYS_INCLUDED_MODULES = ['dashboard'];

    /**
     * @var list<array{pattern: string, score: int, module: string, module_label: string, item: string|null, label: string}>|null
     */
    protected ?array $routeFeatureIndex = null;

    /**
     * Build the filtered two-level navigation tree for the given user and request.
     *
     * @return array{
     *     active_module: string,
     *     has_route_context: bool,
     *     modules: list<array<string, mixed>>,
     *     flat_items: list<array<string, mixed>>
     * }
     */
    public function forUser(?Authenticatable $user, ?Request $request = null): array
    {
        $request ??= request();
        $currentRouteName = $request->route()?->getName();
        $hasRouteContext = is_string($currentRouteName) && $currentRouteName !== '';

        $visibleModules = [];
        $flatItems = [];
        $workspaceId = $user instanceof User ? app(WorkspaceResolver::class)->current($user)?->id : null;
        $planGate = $workspaceId !== null ? app(PlanFeatureGate::class) : null;

        foreach ($this->definitions() as $module) {
            if ($planGate !== null && ! $planGate->allows($workspaceId, $module['id'])) {
                continue;
            }

            $filteredGroups = [];
            $firstUrl = null;
            $firstRoute = null;
            $isModuleActive = false;

            foreach ($module['route_patterns'] as $pattern) {
                if ($request->routeIs($pattern)) {
                    $isModuleActive = true;
                    break;
                }
            }

            foreach ($module['groups'] as $group) {
                $visibleItems = [];

                foreach ($group['items'] as $item) {
                    if (! Route::has($item['route']) || ! $this->canAccess($user, $item['permission'] ?? null) || ! $this->featureEnabled($user, $item['feature'] ?? null)) {
                        continue;
                    }

                    if ($planGate !== null && ! $planGate->allows($workspaceId, $module['id'], self::itemFeatureKey($module['id'], $item['route']))) {
                        continue;
                    }

                    $activePatterns = (array) ($item['active'] ?? $item['route']);
                    $isItemActive = $request->routeIs(...$activePatterns);

                    if ($isItemActive) {
                        $isModuleActive = true;
                    }

                    $url = route($item['route']);

                    if ($firstUrl === null) {
                        $firstUrl = $url;
                        $firstRoute = $item['route'];
                    }

                    $resolvedItem = [
                        'id' => $item['route'],
                        'label' => $item['label'],
                        'route' => $item['route'],
                        'url' => $url,
                        'active' => $activePatterns,
                        'is_active' => $isItemActive,
                        'icon' => $item['icon'],
                        'permission' => $item['permission'] ?? null,
                        'badge' => $item['badge'] ?? null,
                        'keywords' => $item['keywords'] ?? '',
                        'module_id' => $module['id'],
                        'module_label' => $module['label'],
                        'group_label' => $group['label'],
                    ];

                    $visibleItems[] = $resolvedItem;
                    $flatItems[] = $resolvedItem;
                }

                if ($visibleItems !== []) {
                    $filteredGroups[] = [
                        'label' => $group['label'],
                        'items' => $visibleItems,
                    ];
                }
            }

            if ($filteredGroups === [] || $firstUrl === null) {
                continue;
            }

            $visibleModules[] = [
                'id' => $module['id'],
                'label' => $module['label'],
                'short_label' => $module['short_label'] ?? $module['label'],
                'icon' => $module['icon'],
                'route' => $firstRoute,
                'url' => $firstUrl,
                'is_active' => $isModuleActive,
                'groups' => $filteredGroups,
            ];
        }

        $activeModuleId = 'dashboard';
        foreach ($visibleModules as $module) {
            if ($module['is_active']) {
                $activeModuleId = $module['id'];
                break;
            }
        }

        if ($visibleModules !== [] && ! collect($visibleModules)->contains('id', $activeModuleId)) {
            $activeModuleId = $visibleModules[0]['id'];
        }

        $activeModuleData = null;
        foreach ($visibleModules as &$module) {
            $module['is_active'] = $module['id'] === $activeModuleId;
            if ($module['is_active']) {
                $activeModuleData = $module;
            }
        }
        unset($module);

        return [
            'active_module' => $activeModuleId,
            'active_module_data' => $activeModuleData,
            'has_route_context' => $hasRouteContext,
            'modules' => $visibleModules,
            'flat_items' => $flatItems,
        ];
    }

    /**
     * Build searchable navigation groups for GlobalSearchController.
     *
     * @return list<array{label: string, icon: string, items: list<array{id: string, label: string, url: string, search: string}>}>
     */
    public function searchableGroups(?Authenticatable $user, ?Request $request = null): array
    {
        $navigation = $this->forUser($user, $request);
        $groups = [];

        foreach ($navigation['modules'] as $module) {
            $items = [];

            foreach ($module['groups'] as $group) {
                foreach ($group['items'] as $item) {
                    $label = $item['label'];
                    $keywords = $item['keywords'] ?? '';

                    $items[] = [
                        'id' => $item['route'],
                        'label' => $label,
                        'url' => $item['url'],
                        'search' => "{$label} {$module['label']} {$group['label']} {$keywords} {$item['route']}",
                    ];
                }
            }

            if ($items !== []) {
                $groups[] = [
                    'label' => $module['label'],
                    'icon' => $module['icon'],
                    'items' => $items,
                ];
            }
        }

        return $groups;
    }

    /**
     * Every module and menu item a plan can include, keyed by plan feature key.
     *
     * @return array<string, array{label: string, icon: string, locked: bool, items: array<string, array{label: string, group: string, icon: string, route: string}>}>
     */
    public function featureCatalog(): array
    {
        $catalog = [];

        foreach ($this->definitions() as $module) {
            $items = [];

            foreach ($module['groups'] as $group) {
                foreach ($group['items'] as $item) {
                    $items[self::itemFeatureKey($module['id'], $item['route'])] = [
                        'label' => $item['label'],
                        'group' => $group['label'],
                        'icon' => $item['icon'],
                        'route' => $item['route'],
                    ];
                }
            }

            $catalog[$module['id']] = [
                'label' => $module['label'],
                'icon' => $module['icon'],
                'locked' => in_array($module['id'], self::ALWAYS_INCLUDED_MODULES, true),
                'items' => $items,
            ];
        }

        return $catalog;
    }

    /**
     * All feature keys (modules and items) a plan can block.
     *
     * @return list<string>
     */
    public function featureKeys(): array
    {
        $keys = [];

        foreach ($this->featureCatalog() as $moduleKey => $module) {
            if ($module['locked']) {
                continue;
            }

            $keys[] = $moduleKey;
            array_push($keys, ...array_keys($module['items']));
        }

        return array_values(array_unique($keys));
    }

    /**
     * Which modules and menu items each workspace permission unlocks.
     *
     * @return array<string, list<array{module: string, item: string}>>
     */
    public function permissionFeatures(): array
    {
        $map = [];

        foreach ($this->definitions() as $module) {
            foreach ($module['groups'] as $group) {
                foreach ($group['items'] as $item) {
                    $permissions = preg_split('/[|&]/', (string) ($item['permission'] ?? ''));

                    foreach (array_filter(array_map('trim', $permissions)) as $permission) {
                        $map[$permission][] = ['module' => $module['id'], 'item' => self::itemFeatureKey($module['id'], $item['route'])];
                    }
                }
            }
        }

        return $map;
    }

    /**
     * Plan feature key of a menu item, e.g. "commerce:commerce.pos.index".
     */
    public static function itemFeatureKey(string $moduleId, string $route): string
    {
        return $moduleId.':'.Str::after($route, 'user.');
    }

    /**
     * The menu items (or, failing that, modules) a route belongs to, most specific match only.
     * An empty list means the route is not tied to any plan feature.
     *
     * @return list<array{module: string, item: string|null, label: string}>
     */
    public function featuresForRoute(string $routeName): array
    {
        $best = null;
        $matches = [];

        foreach ($this->routeFeatureIndex() as $entry) {
            if (! Str::is($entry['pattern'], $routeName)) {
                continue;
            }

            if ($best === null || $entry['score'] > $best) {
                $best = $entry['score'];
                $matches = [];
            }

            if ($entry['score'] === $best) {
                $matches[] = ['module' => $entry['module'], 'item' => $entry['item'], 'label' => $entry['label']];
            }
        }

        return $matches;
    }

    /**
     * Route patterns of every item and module with a specificity score. Item patterns always outrank
     * module patterns; an item route ending in ".index" also claims its sibling routes (e.g. ".store").
     *
     * @return list<array{pattern: string, score: int, module: string, module_label: string, item: string|null, label: string}>
     */
    protected function routeFeatureIndex(): array
    {
        if ($this->routeFeatureIndex !== null) {
            return $this->routeFeatureIndex;
        }

        $index = [];

        foreach ($this->definitions() as $module) {
            foreach ($module['groups'] as $group) {
                foreach ($group['items'] as $item) {
                    $patterns = (array) ($item['active'] ?? $item['route']);

                    if (str_ends_with($item['route'], '.index')) {
                        $patterns[] = Str::beforeLast($item['route'], '.index').'.*';
                    }

                    foreach (array_unique($patterns) as $pattern) {
                        $index[] = [
                            'pattern' => $pattern,
                            'score' => 10_000 + $this->patternSpecificity($pattern),
                            'module' => $module['id'],
                            'module_label' => $module['label'],
                            'item' => self::itemFeatureKey($module['id'], $item['route']),
                            'label' => $item['label'],
                        ];
                    }
                }
            }

            foreach ($module['route_patterns'] as $pattern) {
                $index[] = [
                    'pattern' => $pattern,
                    'score' => $this->patternSpecificity($pattern),
                    'module' => $module['id'],
                    'module_label' => $module['label'],
                    'item' => null,
                    'label' => $module['label'],
                ];
            }
        }

        return $this->routeFeatureIndex = $index;
    }

    protected function patternSpecificity(string $pattern): int
    {
        $literal = strlen(str_replace('*', '', $pattern));

        return str_contains($pattern, '*') ? $literal : $literal + 1_000;
    }

    /**
     * Determine whether a store-level feature (e.g. wholesale) is switched on for the user's workspace.
     */
    public function featureEnabled(?Authenticatable $user, ?string $feature): bool
    {
        if (! $feature || ! $user instanceof User) {
            return true;
        }

        $workspaceId = app(WorkspaceResolver::class)->current($user)?->id;

        return match ($feature) {
            'wholesale' => StoreFeatures::wholesaleEnabled($workspaceId),
            'retail' => StoreFeatures::retailEnabled($workspaceId),
            default => StoreFeatures::typeHas($workspaceId, $feature),
        };
    }

    /**
     * Determine whether the given user passes the permission expression.
     */
    public function canAccess(?Authenticatable $user, ?string $permission): bool
    {
        if (! $permission) {
            return true;
        }

        if (! $user || ! method_exists($user, 'canAny')) {
            return false;
        }

        if (str_contains($permission, '&')) {
            foreach (explode('&', $permission) as $requiredPermission) {
                $orPermissions = array_filter(array_map('trim', explode('|', $requiredPermission)));
                if ($orPermissions !== [] && ! $user->canAny($orPermissions)) {
                    return false;
                }
            }

            return true;
        }

        $permissions = array_filter(array_map('trim', explode('|', $permission)));

        return $user->canAny($permissions);
    }

    /**
     * Centralized two-level module and contextual sidebar definitions.
     *
     * @return list<array<string, mixed>>
     */
    public function definitions(): array
    {
        return [
            [
                'id' => 'dashboard',
                'label' => __('Dashboard'),
                'short_label' => __('Dashboard'),
                'icon' => 'ph-house',
                'route_patterns' => [
                    'user.dashboard',
                    'user.workspaces.*',
                    'user.support-tickets.*',
                    'user.system-notifications.*',
                    'user.profile.*',
                    'user.two-factor.*',
                    'user.subscription.*',
                ],
                'groups' => [
                    [
                        'label' => __('Workspace'),
                        'items' => [
                            [
                                'label' => __('Dashboard'),
                                'route' => 'user.dashboard',
                                'active' => 'user.dashboard',
                                'icon' => 'ph-house',
                                'permission' => 'workspace.view',
                                'keywords' => 'home overview stats analytics kpi performance',
                            ],
                            [
                                'label' => __('Team & Members'),
                                'route' => 'user.workspaces.team',
                                'active' => 'user.workspaces.team*',
                                'icon' => 'ph-users',
                                'permission' => 'team.manage',
                                'keywords' => 'staff roles permissions members invite',
                            ],
                        ],
                    ],
                    [
                        'label' => __('Account'),
                        'items' => [
                            [
                                'label' => __('Support'),
                                'route' => 'user.support-tickets.index',
                                'active' => 'user.support-tickets.*',
                                'icon' => 'ph-question',
                                'permission' => 'workspace.view',
                                'keywords' => 'help tickets issue support',
                            ],
                            [
                                'label' => __('Notifications'),
                                'route' => 'user.system-notifications.index',
                                'active' => 'user.system-notifications.*',
                                'icon' => 'ph-bell',
                                'permission' => 'workspace.view',
                                'badge' => 'notifications',
                                'keywords' => 'alerts messages bell notifications',
                            ],
                            [
                                'label' => __('My profile'),
                                'route' => 'user.profile.edit',
                                'active' => ['user.profile.*', 'user.two-factor.*'],
                                'icon' => 'ph-user-circle',
                                'permission' => 'workspace.view',
                                'keywords' => 'profile account password security locale timezone 2fa',
                            ],
                            [
                                'label' => __('Subscription'),
                                'route' => 'user.subscription.show',
                                'active' => 'user.subscription.*',
                                'icon' => 'ph-credit-card',
                                'permission' => 'subscription.manage',
                                'keywords' => 'billing plan subscription upgrade',
                            ],
                        ],
                    ],
                ],
            ],
            [
                'id' => 'inbox',
                'label' => __('Inbox'),
                'short_label' => __('Inbox'),
                'icon' => 'ph-chat-text',
                'route_patterns' => [
                    'user.inbox.*',
                ],
                'groups' => [
                    [
                        'label' => __('Conversations'),
                        'items' => [
                            [
                                'label' => __('Inbox'),
                                'route' => 'user.inbox.index',
                                'active' => 'user.inbox.*',
                                'icon' => 'ph-chat-text',
                                'permission' => 'inbox.view|inbox.assigned_only',
                                'keywords' => 'chat conversations messages replies omnichannel',
                            ],
                        ],
                    ],
                ],
            ],
            [
                'id' => 'crm',
                'label' => __('CRM'),
                'short_label' => __('CRM'),
                'icon' => 'ph-users-three',
                'route_patterns' => [
                    'user.contacts.*',
                    'user.crm.*',
                    'user.leads.*',
                    'user.groups.*',
                    'user.segments.*',
                    'user.tags.*',
                    'user.imports.*',
                ],
                'groups' => [
                    [
                        'label' => __('Customers'),
                        'items' => [
                            [
                                'label' => __('Contacts'),
                                'route' => 'user.contacts.index',
                                'active' => 'user.contacts.*',
                                'icon' => 'ph-users-three',
                                'permission' => 'contacts.view|contacts.assigned_only',
                                'keywords' => 'people customers phone directory',
                            ],
                            [
                                'label' => __('CRM'),
                                'route' => 'user.crm.index',
                                'active' => 'user.crm.*',
                                'icon' => 'ph-kanban',
                                'permission' => 'crm.view',
                                'keywords' => 'pipeline deals stages tasks board',
                            ],
                            [
                                'label' => __('Generated Leads'),
                                'route' => 'user.leads.index',
                                'active' => 'user.leads.*',
                                'icon' => 'ph-user-focus',
                                'permission' => 'leads.view',
                                'keywords' => 'prospects captured leads ai lead generation',
                            ],
                        ],
                    ],
                    [
                        'label' => __('Segmentation & Data'),
                        'items' => [
                            [
                                'label' => __('Groups'),
                                'route' => 'user.groups.index',
                                'active' => ['user.groups.*', 'user.segments.*'],
                                'icon' => 'ph-folders',
                                'permission' => 'contacts.manage',
                                'keywords' => 'segments lists contact groups audience',
                            ],
                            [
                                'label' => __('Contact Tags'),
                                'route' => 'user.tags.index',
                                'active' => 'user.tags.*',
                                'icon' => 'ph-tag',
                                'permission' => 'contacts.manage',
                                'keywords' => 'tags labels contact segmentation',
                            ],
                            [
                                'label' => __('Import History'),
                                'route' => 'user.imports.history',
                                'active' => 'user.imports.*',
                                'icon' => 'ph-upload-simple',
                                'permission' => 'contacts.manage',
                                'keywords' => 'csv import contacts upload history',
                            ],
                        ],
                    ],
                ],
            ],
            [
                'id' => 'marketing',
                'label' => __('Marketing'),
                'short_label' => __('Marketing'),
                'icon' => 'ph-paper-plane-tilt',
                'route_patterns' => [
                    'user.campaigns.*',
                    'user.message-templates.*',
                ],
                'groups' => [
                    [
                        'label' => __('Campaigns'),
                        'items' => [
                            [
                                'label' => __('Campaigns'),
                                'route' => 'user.campaigns.index',
                                'active' => 'user.campaigns.*',
                                'icon' => 'ph-paper-plane-tilt',
                                'permission' => 'campaigns.view',
                                'keywords' => 'broadcast send campaign marketing reports',
                            ],
                            [
                                'label' => __('Templates'),
                                'route' => 'user.message-templates.index',
                                'active' => 'user.message-templates.*',
                                'icon' => 'ph-file-text',
                                'permission' => 'templates.manage',
                                'keywords' => 'message templates whatsapp approval',
                            ],
                        ],
                    ],
                ],
            ],
            [
                'id' => 'meta',
                'label' => __('Facebook & Instagram'),
                'short_label' => __('Meta'),
                'icon' => 'ph-meta-logo',
                'route_patterns' => [
                    'user.meta-ads.*',
                    'user.meta-social.posts.*',
                    'user.meta-social.offers.*',
                    'user.meta-social.business.*',
                ],
                'groups' => [
                    [
                        'label' => __('Ads'),
                        'items' => [
                            [
                                'label' => __('Ad results'),
                                'route' => 'user.meta-ads.index',
                                'active' => 'user.meta-ads.index',
                                'icon' => 'ph-chart-line-up',
                                'permission' => 'meta-ads.view',
                                'keywords' => 'facebook instagram ads results spend roas report',
                            ],
                            [
                                'label' => __('My ads'),
                                'route' => 'user.meta-ads.ads.index',
                                'active' => 'user.meta-ads.ads.index',
                                'icon' => 'ph-megaphone',
                                'permission' => 'meta-ads.manage',
                                'keywords' => 'facebook instagram ads start pause delete budget',
                            ],
                            [
                                'label' => __('Create ad'),
                                'route' => 'user.meta-ads.ads.create',
                                'active' => 'user.meta-ads.ads.create',
                                'icon' => 'ph-plus-circle',
                                'permission' => 'meta-ads.manage',
                                'keywords' => 'create ad promote product boost post partnership creator branded content',
                            ],
                        ],
                    ],
                    [
                        'label' => __('Posts'),
                        'items' => [
                            [
                                'label' => __('Page & Instagram posts'),
                                'route' => 'user.meta-social.posts.index',
                                'active' => 'user.meta-social.posts.*',
                                'icon' => 'ph-note-pencil',
                                'permission' => 'meta-social.publish',
                                'keywords' => 'facebook page instagram post publish schedule',
                            ],
                            [
                                'label' => __('Facebook Live'),
                                'route' => 'user.commerce.storefront.live',
                                'active' => 'user.commerce.storefront.live',
                                'icon' => 'ph-broadcast',
                                'permission' => 'commerce.storefront.settings|commerce.storefront.marketing',
                                'keywords' => 'facebook live video stream',
                            ],
                        ],
                    ],
                    [
                        'label' => __('Messenger'),
                        'items' => [
                            [
                                'label' => __('Offer subscribers'),
                                'route' => 'user.meta-social.offers.index',
                                'active' => 'user.meta-social.offers.*',
                                'icon' => 'ph-bell-ringing',
                                'permission' => 'meta-social.manage',
                                'keywords' => 'messenger offers marketing messages subscribers get messages broadcast',
                            ],
                        ],
                    ],
                    [
                        'label' => __('Setup'),
                        'items' => [
                            [
                                'label' => __('Meta Business connection'),
                                'route' => 'user.meta-social.business.show',
                                'active' => 'user.meta-social.business.*',
                                'icon' => 'ph-plugs-connected',
                                'permission' => 'meta-social.manage',
                                'keywords' => 'meta business connect ad accounts pages instagram reconnect permissions',
                            ],
                            [
                                'label' => __('Product catalog'),
                                'route' => 'user.commerce.catalog',
                                'active' => 'user.commerce.catalog*',
                                'icon' => 'ph-storefront',
                                'permission' => 'commerce.catalog.manage',
                                'keywords' => 'meta catalog facebook shop instagram shopping product sync',
                            ],
                        ],
                    ],
                ],
            ],
            [
                'id' => 'automation',
                'label' => __('Automation & AI'),
                'short_label' => __('Automation'),
                'icon' => 'ph-robot',
                'route_patterns' => [
                    'user.automations.*',
                    'user.auto-replies.*',
                    'user.chatbots.*',
                    'user.knowledge-bases.*',
                ],
                'groups' => [
                    [
                        'label' => __('Automation'),
                        'items' => [
                            [
                                'label' => __('Automations'),
                                'route' => 'user.automations.index',
                                'active' => 'user.automations.*',
                                'icon' => 'ph-flow-arrow',
                                'permission' => 'automations.manage',
                                'keywords' => 'workflow builder trigger flow automation',
                            ],
                            [
                                'label' => __('Auto Replies'),
                                'route' => 'user.auto-replies.index',
                                'active' => 'user.auto-replies.*',
                                'icon' => 'ph-arrow-bend-up-left',
                                'permission' => 'automations.manage',
                                'keywords' => 'automatic reply autoresponder keyword rules',
                            ],
                            [
                                'label' => __('Chatbots'),
                                'route' => 'user.chatbots.index',
                                'active' => [
                                    'user.chatbots.index',
                                    'user.chatbots.create',
                                    'user.chatbots.config',
                                    'user.chatbots.store',
                                    'user.chatbots.update',
                                    'user.chatbots.toggle',
                                    'user.chatbots.destroy',
                                    'user.chatbots.test',
                                ],
                                'icon' => 'ph-robot',
                                'permission' => 'chatbots.manage',
                                'keywords' => 'bot ai assistant persona chatbot',
                            ],
                            [
                                'label' => __('Knowledge Bases'),
                                'route' => 'user.knowledge-bases.index',
                                'active' => 'user.knowledge-bases.*',
                                'icon' => 'ph-books',
                                'permission' => 'chatbots.manage',
                                'keywords' => 'knowledge documents training rag embeddings',
                            ],
                            [
                                'label' => __('Website Widgets'),
                                'route' => 'user.chatbots.widgets.index',
                                'active' => 'user.chatbots.widgets.*',
                                'icon' => 'ph-browser',
                                'permission' => 'chatbots.manage',
                                'keywords' => 'widget website embed live chat',
                            ],
                        ],
                    ],
                ],
            ],
            [
                'id' => 'commerce',
                'label' => __('Commerce'),
                'short_label' => __('Commerce'),
                'icon' => 'ph-shopping-bag',
                'route_patterns' => [
                    'user.commerce.*',
                    'user.shipping.*',
                    'user.manufacturing.*',
                ],
                'groups' => [
                    [
                        'label' => __('Sales'),
                        'items' => [
                            [
                                'label' => __('POS'),
                                'route' => 'user.commerce.pos.index',
                                'active' => 'user.commerce.pos.*',
                                'icon' => 'ph-cash-register',
                                'permission' => 'commerce.pos.use',
                                'keywords' => 'point of sale register checkout retail',
                            ],
                            [
                                'label' => __('Orders'),
                                'route' => 'user.commerce.orders.index',
                                'active' => [
                                    'user.commerce.orders.index',
                                    'user.commerce.orders.show',
                                    'user.commerce.orders.create',
                                    'user.commerce.orders.complete*',
                                    'user.commerce.orders.packing-slip',
                                    'user.commerce.orders.receipt',
                                ],
                                'icon' => 'ph-package',
                                'permission' => 'commerce.orders.view',
                                'keywords' => 'orders fulfillment packing slip invoices',
                            ],
                            [
                                'label' => __('Custom invoices'),
                                'route' => 'user.commerce.custom-invoices.index',
                                'active' => 'user.commerce.custom-invoices.*',
                                'icon' => 'ph-receipt',
                                'permission' => 'commerce.invoices.view',
                                'keywords' => 'custom invoice bill quote request',
                            ],
                            [
                                'label' => __('Payment services'),
                                'route' => 'user.commerce.payment-services.index',
                                'active' => 'user.commerce.payment-services.*',
                                'icon' => 'ph-credit-card',
                                'permission' => 'commerce.orders.settings',
                                'keywords' => 'payments methods bank mobile money',
                            ],
                            [
                                'label' => __('Payment receivers'),
                                'route' => 'user.commerce.receivers.index',
                                'active' => 'user.commerce.receivers.*',
                                'icon' => 'ph-hand-coins',
                                'permission' => 'commerce.orders.payments.view',
                                'keywords' => 'receivers zelle venmo cash app chime remitly western union moneygram ledger balance settlement',
                            ],
                            [
                                'label' => __('Order settings'),
                                'route' => 'user.commerce.orders.settings',
                                'active' => 'user.commerce.orders.settings*',
                                'icon' => 'ph-gear',
                                'permission' => 'commerce.orders.settings',
                                'keywords' => 'order settings rules reservation',
                            ],
                        ],
                    ],
                    [
                        'label' => __('Catalog'),
                        'items' => [
                            [
                                'label' => __('Products'),
                                'route' => 'user.commerce.products.index',
                                'active' => 'user.commerce.products.*',
                                'icon' => 'ph-t-shirt',
                                'permission' => 'commerce.products.view',
                                'keywords' => 'products catalog items',
                            ],
                            [
                                'label' => __('Inventory'),
                                'route' => 'user.commerce.inventory.index',
                                'active' => 'user.commerce.inventory.*',
                                'icon' => 'ph-stack',
                                'permission' => 'commerce.products.view',
                                'keywords' => 'inventory stock quantity low stock out of stock restock',
                            ],
                            [
                                'label' => __('Categories'),
                                'route' => 'user.commerce.categories.index',
                                'active' => 'user.commerce.categories.*',
                                'icon' => 'ph-tree-structure',
                                'permission' => 'commerce.products.view',
                                'keywords' => 'product categories taxonomy',
                            ],
                            [
                                'label' => __('Brands'),
                                'route' => 'user.commerce.brands.index',
                                'active' => 'user.commerce.brands.*',
                                'icon' => 'ph-seal-check',
                                'permission' => 'commerce.products.view',
                                'keywords' => 'product brands manufacturers',
                            ],
                            [
                                'label' => __('Variants & Sizes'),
                                'route' => 'user.commerce.variants.index',
                                'active' => 'user.commerce.variants.*',
                                'icon' => 'ph-squares-four',
                                'permission' => 'commerce.products.view',
                                'keywords' => 'variants sizes colors options presets',
                            ],
                            [
                                'label' => __('Country Prices'),
                                'route' => 'user.commerce.country-prices.index',
                                'active' => 'user.commerce.country-prices.*',
                                'icon' => 'ph-globe',
                                'permission' => 'commerce.products.view',
                                'keywords' => 'country region prices international shipping usa currency',
                            ],
                            [
                                'label' => __('Smart Fit'),
                                'route' => 'user.commerce.smart-fit.index',
                                'active' => 'user.commerce.smart-fit.*',
                                'icon' => 'ph-ruler',
                                'permission' => 'commerce.products.view',
                                'keywords' => 'smart fit find my size chart measurements recommendation feedback',
                            ],
                            [
                                'label' => __('Audiences'),
                                'route' => 'user.commerce.audiences.index',
                                'active' => 'user.commerce.audiences.*',
                                'icon' => 'ph-users-three',
                                'permission' => 'commerce.products.view',
                                'keywords' => 'product audiences target',
                            ],
                            [
                                'label' => __('Custom Order Boxes'),
                                'route' => 'user.commerce.pack-templates.index',
                                'active' => 'user.commerce.pack-templates.*',
                                'icon' => 'ph-package',
                                'permission' => 'commerce.pack-templates.manage',
                                'feature' => 'retail',
                                'keywords' => 'custom order boxes box weight retail pack templates',
                            ],
                            [
                                'label' => __('Meta Catalog'),
                                'route' => 'user.commerce.catalog',
                                'active' => 'user.commerce.catalog*',
                                'icon' => 'ph-storefront',
                                'permission' => 'commerce.catalog.manage',
                                'keywords' => 'meta facebook whatsapp catalog feed sync',
                            ],
                        ],
                    ],
                    [
                        'label' => __('Customers'),
                        'items' => [
                            [
                                'label' => __('Customers'),
                                'route' => 'user.commerce.customers.index',
                                'active' => 'user.commerce.customers.*',
                                'icon' => 'ph-users',
                                'permission' => 'commerce.customers.view',
                                'keywords' => 'customers buyers accounts storefront mobile app',
                            ],
                            [
                                'label' => __('Carts'),
                                'route' => 'user.commerce.carts.index',
                                'active' => 'user.commerce.carts.*',
                                'icon' => 'ph-shopping-cart',
                                'permission' => 'commerce.customers.view',
                                'keywords' => 'carts cart basket abandoned offline customers shoppers items',
                            ],
                            [
                                'label' => __('Customer Badges'),
                                'route' => 'user.commerce.badges.index',
                                'active' => 'user.commerce.badges.*',
                                'icon' => 'ph-medal',
                                'permission' => 'commerce.badges.view',
                                'keywords' => 'badges loyalty tiers levels silver gold platinum member discount free shipping',
                            ],
                            [
                                'label' => __('Live Chat'),
                                'route' => 'user.commerce.live-chat.index',
                                'active' => 'user.commerce.live-chat.*',
                                'icon' => 'ph-chats-circle',
                                'permission' => 'commerce.live-sales.view',
                                'keywords' => 'live chat visitors crm customers messages call video follow up',
                            ],
                            [
                                'label' => __('Visitors'),
                                'route' => 'user.commerce.visitors.index',
                                'active' => 'user.commerce.visitors.*',
                                'icon' => 'ph-globe-hemisphere-west',
                                'permission' => 'commerce.customers.view',
                                'keywords' => 'visitors traffic analytics city cities country ip live storefront activity overview',
                            ],
                        ],
                    ],
                    [
                        'label' => __('Storefront & Growth'),
                        'items' => [
                            [
                                'label' => __('Trend Lab'),
                                'route' => 'user.commerce.trend-lab.index',
                                'active' => 'user.commerce.trend-lab.*',
                                'icon' => 'ph-lightbulb',
                                'permission' => 'commerce.trend-lab.view',
                                'keywords' => 'trend lab ideas votes suggest style color season demand production samples pre-order',
                            ],
                            [
                                'label' => __('Storefront'),
                                'route' => 'user.commerce.storefront.index',
                                'active' => 'user.commerce.storefront.index',
                                'icon' => 'ph-browser',
                                'permission' => 'commerce.storefront.settings|commerce.storefront.pages|commerce.storefront.marketing|commerce.storefront.domains|commerce.storefront.reviews|commerce.storefront.credentials',
                                'keywords' => 'storefront theme colors domains pages sliders menus coupons reviews cms',
                            ],
                            [
                                'label' => __('Live Streams'),
                                'route' => 'user.commerce.storefront.live',
                                'active' => 'user.commerce.storefront.live',
                                'icon' => 'ph-broadcast',
                                'permission' => 'commerce.storefront.settings|commerce.storefront.marketing',
                                'keywords' => 'live stream broadcast schedule webrtc facebook simulcast',
                            ],
                            [
                                'label' => __('Videos'),
                                'route' => 'user.commerce.storefront.videos',
                                'active' => 'user.commerce.storefront.videos*',
                                'icon' => 'ph-video-camera',
                                'permission' => 'commerce.storefront.settings|commerce.storefront.marketing',
                                'keywords' => 'video upload mp4 youtube link vod recorded replay hero slider storefront videos',
                            ],
                            [
                                'label' => __('Live Settings'),
                                'route' => 'user.commerce.storefront.live-settings',
                                'active' => 'user.commerce.storefront.live-settings*',
                                'icon' => 'ph-sliders-horizontal',
                                'permission' => 'commerce.storefront.settings',
                                'keywords' => 'live settings webrtc stun turn reverb facebook live simulcast connect',
                            ],
                            [
                                'label' => __('Referrals'),
                                'route' => 'user.commerce.referrals.index',
                                'active' => 'user.commerce.referrals.*',
                                'icon' => 'ph-gift',
                                'permission' => 'commerce.referrals.view',
                                'keywords' => 'referral refer earn rewards wallet cash-in cashin target slabs',
                            ],
                            [
                                'label' => __('Refund Management'),
                                'route' => 'user.commerce.refunds.index',
                                'active' => 'user.commerce.refunds.*',
                                'icon' => 'ph-arrow-u-up-left',
                                'permission' => 'commerce.refunds.view',
                                'feature' => 'referral',
                                'keywords' => 'refund return money back referrer review approve reject',
                            ],
                            [
                                'label' => __('Withdrawals'),
                                'route' => 'user.commerce.withdrawals.index',
                                'active' => 'user.commerce.withdrawals.*',
                                'icon' => 'ph-hand-coins',
                                'permission' => 'commerce.referrals.view',
                                'feature' => 'referral',
                                'keywords' => 'withdraw withdrawal schedule payout bkash nagad rocket bank window weekly monthly',
                            ],
                        ],
                    ],
                    [
                        'label' => __('Custom manufacturing'),
                        'items' => [
                            ['label' => __('Dashboard'), 'route' => 'user.manufacturing.dashboard', 'active' => 'user.manufacturing.dashboard', 'icon' => 'ph-factory', 'permission' => 'manufacturing.inquiries.view|manufacturing.inquiries.view_all|manufacturing.reports.view', 'keywords' => 'manufacturing custom order b2b garment'],
                            ['label' => __('Inquiries'), 'route' => 'user.manufacturing.inquiries.index', 'active' => 'user.manufacturing.inquiries.*', 'icon' => 'ph-chats-circle', 'permission' => 'manufacturing.inquiries.view|manufacturing.inquiries.view_all', 'keywords' => 'manufacturing inquiries quotation sample'],
                            ['label' => __('Orders & production'), 'route' => 'user.manufacturing.orders.index', 'active' => 'user.manufacturing.orders.*', 'icon' => 'ph-t-shirt', 'permission' => 'manufacturing.inquiries.view|manufacturing.inquiries.view_all', 'keywords' => 'manufacturing production orders stages shipment'],
                            ['label' => __('Reports'), 'route' => 'user.manufacturing.reports.index', 'active' => 'user.manufacturing.reports.*', 'icon' => 'ph-chart-bar', 'permission' => 'manufacturing.reports.view', 'keywords' => 'manufacturing reports'],
                            ['label' => __('Factory & gallery'), 'route' => 'user.manufacturing.factory.edit', 'active' => 'user.manufacturing.factory.*', 'icon' => 'ph-images', 'permission' => 'manufacturing.settings.manage', 'keywords' => 'manufacturing factory profile gallery photos storefront'],
                            ['label' => __('Settings'), 'route' => 'user.manufacturing.settings.edit', 'active' => 'user.manufacturing.settings.*', 'icon' => 'ph-gear-six', 'permission' => 'manufacturing.settings.manage', 'keywords' => 'manufacturing settings custom order storefront'],
                        ],
                    ],
                    [
                        'label' => __('Shipping'),
                        'items' => [
                            [
                                'label' => __('Shipping Overview'),
                                'route' => 'user.shipping.overview',
                                'active' => 'user.shipping.overview',
                                'icon' => 'ph-squares-four',
                                'permission' => 'shipping.shipments.view',
                                'keywords' => 'shipping overview dashboard shipments exceptions',
                            ],
                            [
                                'label' => __('Shipments'),
                                'route' => 'user.shipping.shipments.index',
                                'active' => 'user.shipping.shipments.*',
                                'icon' => 'ph-package',
                                'permission' => 'shipping.shipments.view',
                                'keywords' => 'shipments new shipment tracking number status search booking label carton',
                            ],
                            [
                                'label' => __('Rates & Quotes'),
                                'route' => 'user.shipping.calculator',
                                'active' => ['user.shipping.calculator*', 'user.shipping.comparison', 'user.shipping.remote-areas.*'],
                                'icon' => 'ph-scales',
                                'permission' => 'shipping.shipments.view',
                                'keywords' => 'rate calculator comparison quotes ups fedex aramex agent lowest remote area zip postal weight',
                            ],
                            [
                                'label' => __('Bills & Payments'),
                                'route' => 'user.shipping.invoices.index',
                                'active' => ['user.shipping.invoices.*', 'user.shipping.payments.*', 'user.shipping.billing.*'],
                                'icon' => 'ph-receipt',
                                'permission' => 'shipping.billing.view',
                                'keywords' => 'courier agent invoice upload reconcile billing variance payment receipt statement balance',
                            ],
                            [
                                'label' => __('Profit & Loss'),
                                'route' => 'user.shipping.reports.index',
                                'active' => ['user.shipping.reports.*', 'user.shipping.product-costs.*'],
                                'icon' => 'ph-chart-line-up',
                                'permission' => 'shipping.reports.view',
                                'keywords' => 'shipping profit loss report cost per set product cost',
                            ],
                        ],
                    ],
                    [
                        'label' => __('Shipping Setup'),
                        'items' => [
                            [
                                'label' => __('Couriers & Agents'),
                                'route' => 'user.shipping.agents.index',
                                'active' => ['user.shipping.agents.*', 'user.shipping.charts.*', 'user.shipping.carriers.*'],
                                'icon' => 'ph-handshake',
                                'permission' => 'shipping.agents.view',
                                'keywords' => 'shipping agents rate chart courier accounts api ups fedex aramex credentials booking',
                            ],
                            [
                                'label' => __('Storefront Shipping'),
                                'route' => 'user.shipping.index',
                                'active' => ['user.shipping.index', 'user.shipping.zones.*', 'user.shipping.rates.*', 'user.shipping.methods.*', 'user.shipping.settings*'],
                                'icon' => 'ph-globe-hemisphere-west',
                                'permission' => 'shipping.manage',
                                'keywords' => 'storefront shipping zones rates methods settings delivery regions checkout',
                            ],
                            [
                                'label' => __('Shipping Audit Log'),
                                'route' => 'user.shipping.audit.index',
                                'active' => 'user.shipping.audit.*',
                                'icon' => 'ph-clock-counter-clockwise',
                                'permission' => 'shipping.audit.view',
                                'keywords' => 'shipping audit log history overrides',
                            ],
                        ],
                    ],
                ],
            ],
            [
                'id' => 'channels',
                'label' => __('Channels'),
                'short_label' => __('Channels'),
                'icon' => 'ph-plugs-connected',
                'route_patterns' => [
                    'user.channels.*',
                    'user.whatsapp-cloud.*',
                    'user.meta-social.setup*',
                    'user.tiktok.*',
                    'user.telegram.*',
                    'user.email.*',
                    'user.sms.*',
                    'user.social-widgets.*',
                ],
                'groups' => [
                    [
                        'label' => __('Channels'),
                        'items' => [
                            [
                                'label' => __('All channels'),
                                'route' => 'user.channels.index',
                                'active' => 'user.channels.*',
                                'icon' => 'ph-plugs-connected',
                                'permission' => 'workspace.view',
                                'keywords' => 'channels connect hub integrations',
                            ],
                            [
                                'label' => __('WhatsApp Cloud'),
                                'route' => 'user.whatsapp-cloud.channel-setup',
                                'active' => 'user.whatsapp-cloud.channel-setup*',
                                'icon' => 'ph-whatsapp-logo',
                                'permission' => 'channels.manage',
                                'keywords' => 'whatsapp cloud api phone waba connect',
                            ],
                            [
                                'label' => __('Customer Login'),
                                'route' => 'user.whatsapp-cloud.customer-login',
                                'active' => 'user.whatsapp-cloud.customer-login*',
                                'icon' => 'ph-key',
                                'permission' => 'channels.manage&commerce.orders.settings',
                                'keywords' => 'whatsapp otp customer login auth storefront',
                            ],
                            [
                                'label' => __('Social'),
                                'route' => 'user.meta-social.setup',
                                'active' => 'user.meta-social.setup*',
                                'icon' => 'ph-share-network',
                                'permission' => 'meta-social.manage',
                                'keywords' => 'facebook messenger instagram threads social',
                            ],
                            [
                                'label' => __('Telegram'),
                                'route' => 'user.telegram.index',
                                'active' => 'user.telegram.*',
                                'icon' => 'ph-telegram-logo',
                                'permission' => 'telegram.manage',
                                'keywords' => 'telegram bot channel connect',
                            ],
                            [
                                'label' => __('TikTok'),
                                'route' => 'user.tiktok.index',
                                'active' => ['user.tiktok.index', 'user.tiktok.connect', 'user.tiktok.callback', 'user.tiktok.disconnect'],
                                'icon' => 'ph-tiktok-logo',
                                'permission' => 'tiktok.manage',
                                'keywords' => 'tiktok shop account connect',
                            ],
                            [
                                'label' => __('TikTok posts'),
                                'route' => 'user.tiktok.posts.index',
                                'active' => 'user.tiktok.posts.*',
                                'icon' => 'ph-video-camera',
                                'permission' => 'tiktok.manage',
                                'keywords' => 'tiktok video post publish upload drafts',
                            ],
                            [
                                'label' => __('Email'),
                                'route' => 'user.email.index',
                                'active' => 'user.email.*',
                                'icon' => 'ph-envelope-simple',
                                'permission' => 'email.manage',
                                'keywords' => 'email smtp channel setup',
                            ],
                            [
                                'label' => __('SMS'),
                                'route' => 'user.sms.index',
                                'active' => 'user.sms.*',
                                'icon' => 'ph-chat-text',
                                'permission' => 'sms.manage',
                                'keywords' => 'sms text gateway channel',
                            ],
                            [
                                'label' => __('Widgets'),
                                'route' => 'user.social-widgets.library',
                                'active' => 'user.social-widgets.*',
                                'icon' => 'ph-squares-four',
                                'permission' => 'meta-social.manage',
                                'keywords' => 'social widgets instagram feed embed',
                            ],
                        ],
                    ],
                ],
            ],
        ];
    }
}
