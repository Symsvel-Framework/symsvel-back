<?php

declare(strict_types=1);

namespace App;

use SymSvel\Module\Menus\Declaration\NavigationDefinitionProvider;
use SymSvel\Module\Menus\Declaration\NavigationPlacement;
use SymSvel\Module\Menus\Declaration\NavigationRoute;

/** Synthetic host placements, copied only into the isolated HTTP fixture. */
final class QualificationNavigationProvider implements NavigationDefinitionProvider
{
    public function definitions(): iterable
    {
        yield new NavigationPlacement('bo','sidebar','bo.menus.navigation');
        yield new NavigationPlacement('front','footer','bo.menus.navigation');
        yield new NavigationPlacement('app','sidebar','bo.menus.navigation');
        yield new NavigationRoute('bo','contents.index','bo.contents.title',authenticatedPath:'/contents',boResource:'contents',boAction:'list');
        yield new NavigationRoute('app','qualification.account','app.system.dashboard.title',authenticatedPath:'/dashboard');
    }
}
