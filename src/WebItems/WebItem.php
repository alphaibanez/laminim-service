<?php

namespace Lkt\WebItems;

use Lkt\WebItems\Enums\WebItemAction;
use Lkt\WebItems\Enums\WebItemAdminMenuRegister;

class WebItem
{
    protected static array $WEB_ITEMS = [];

    /** @var WebItemAction[] */
    protected array $enabledPublicActions = [];

    /** @var WebItemAction[] */
    protected array $enabledAppActions = [];

    /** @var WebItemAction[] */
    protected array $enabledAdminActions = [];

    protected array $appAccessPoliciesPerAction = [];

    protected array $adminAccessPoliciesPerAction = [];

    protected string $menuGroup = '';

    public function __construct(
        readonly public string $component,
        readonly public string|null $publicComponentName = null,
        readonly public WebItemAdminMenuRegister $includeInAdminMenu = WebItemAdminMenuRegister::Never,
    )
    {}

    public function setAppActionAccessPolicy(WebItemAction $action, string $accessPolicy): static
    {
        $this->appAccessPoliciesPerAction[$action->value] = $accessPolicy;
        return $this;
    }

    public function getAppActionAccessPolicy(WebItemAction $action): string
    {
        return trim($this->appAccessPoliciesPerAction[$action->value]);
    }

    public function setAdminActionAccessPolicy(WebItemAction $action, string $accessPolicy): static
    {
        $this->adminAccessPoliciesPerAction[$action->value] = $accessPolicy;
        return $this;
    }

    public function getAdminActionAccessPolicy(WebItemAction $action): string
    {
        return trim($this->adminAccessPoliciesPerAction[$action->value]);
    }

    /** @param WebItemAction[]|string[] $actions */
    public function setEnabledPublicActions(array $actions): static
    {
        $tmp = [];
        foreach ($actions as $action) {
            if (!$action instanceof WebItemAction) {
                $action = WebItemAction::tryFrom($action);
            }

            if ($action instanceof WebItemAction) $tmp[] = $action;
        }
        $this->enabledPublicActions = $tmp;
        return $this;
    }

    /** @param WebItemAction[]|string[] $actions */
    public function setEnabledAppActions(array $actions): static
    {
        $tmp = [];
        foreach ($actions as $action) {
            if (!$action instanceof WebItemAction) {
                $action = WebItemAction::tryFrom($action);
            }

            if ($action instanceof WebItemAction) $tmp[] = $action;
        }
        $this->enabledAppActions = $tmp;
        return $this;
    }

    /** @param WebItemAction[]|string[] $actions */
    public function setEnabledAdminActions(array $actions): static
    {
        $tmp = [];
        foreach ($actions as $action) {
            if (!$action instanceof WebItemAction) {
                $action = WebItemAction::tryFrom($action);
            }

            if ($action instanceof WebItemAction) $tmp[] = $action;
        }
        $this->enabledAdminActions = $tmp;
        return $this;
    }

    public function getEnabledPublicActions(): array
    {
        return $this->enabledPublicActions;
    }

    public function getEnabledAppActions(): array
    {
        return $this->enabledAppActions;
    }

    public function getEnabledAdminActions(): array
    {
        return $this->enabledAdminActions;
    }

    public static function define(string $component, string|null $publicComponentName = null, WebItemAdminMenuRegister $includeInAdminMenu): static
    {
        return new static($component, $publicComponentName, $includeInAdminMenu);
    }

    public static function register(self $webItem): void
    {
        static::$WEB_ITEMS[$webItem->component] = $webItem;
    }

    public static function defineAndRegister(string $component, string|null $publicComponentName = null, WebItemAdminMenuRegister $includeInAdminMenu): static
    {
        $ins = static::define($component, $publicComponentName, $includeInAdminMenu);
        static::register($ins);
        return $ins;
    }

    public static function detectWebItem(string $component):?static
    {
        if (isset(static::$WEB_ITEMS[$component])) return static::$WEB_ITEMS[$component];

        $filtered = array_filter(static::$WEB_ITEMS, function (WebItem $item) use ($component) {
            return $item->publicComponentName === $component;
        });

        if (count($filtered) > 0) {
            $filtered = array_values($filtered);
            return $filtered[0];
        }

        return null;
    }

    /**
     * @return WebItem[]
     */
    public static function getAll(): array
    {
        return static::$WEB_ITEMS;
    }

    public function setMenuGroup(string $key): static
    {
        $this->menuGroup = $key;
        return $this;
    }

    public function getMenuGroup(): string
    {
        return $this->menuGroup;
    }
}