<?php

namespace Amplify\System\Cms\Widgets\Menu;

use Amplify\Frontend\Abstracts\BaseComponent;
use Amplify\System\Backend\Models\Contact;
use Amplify\System\Cms\Models\Menu;
use Amplify\System\Cms\Traits\DefaultMenuTrait;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Session;

/**
 * @class AccountMenu
 */
class AccountMenu extends BaseComponent
{
    use DefaultMenuTrait;

    public Collection $menus;

    public array $userPermissions;

    public string $avatar;

    private ?string $menuCode;

    public Contact $contact;

    /**
     * Create a new component instance.
     */
    public function __construct(public bool $showContactAvatar = false, public bool $showIcon = false)
    {
        parent::__construct();

        $this->userPermissions = [];

        $this->menuCode = config('amplify.frontend.user_account_top_menu', 'account-menu');

        $this->setMenuGroup($this->menuCode);

        $this->defaultCss = ' account flex-shrink-0';

        $this->contact = customer_check()
            ? customer(true)
            : new Contact(['name' => 'Sign In']);
    }

    /**
     * Get the view / contents that represent the component.
     */
    public function render(): View|\Closure|string
    {
        $this->menus = Cache::remember(Session::token().'-account-menu', HOUR, function () {

            $this->userPermissions = customer_permissions();

            $menus = collect();
            Menu::query()
                ->select('menus.*')
                ->join('menu_groups', function ($join) {
                    return $join->on('menus.group_id', '=', 'menu_groups.id')
                        ->where('menu_groups.short_code', $this->menuCode);
                })
                ->whereNull('menus.parent_id')
                ->where('menus.enabled', true)
                ->orderBy('menus.lft')
                ->with(['permissions', 'children'])
                ->get()->each(function (Menu $menu) use ($menus) {
                    $this->push($menu, $menus);
                });

            return $menus;
        });

        $this->setActiveMenu($this->menus);

        $this->avatar = ($this->showContactAvatar && customer_check())
            ? generateUserAvatar($this->contact->name)
            : '';

        return view('cms::menu.account-menu');
    }

    public function htmlAttributes(): string
    {
        $this->attributes = $this->attributes->merge([
            'id' => 'show-account',
            'title' => $this->contact->name,
            'data-title' => $this->contact->name,
            'class' => 'account',
        ]);

        return parent::htmlAttributes();
    }
}
