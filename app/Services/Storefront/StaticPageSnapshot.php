<?php

namespace App\Services\Storefront;

final readonly class StaticPageSnapshot
{
    /**
     * @param  array<string, array{label:?string,title:?string,subtitle:?string,body:?string,items:array<string,array{label:?string,title:?string,text:?string}>}>  $sections
     * @param  list<string>  $sectionOrder
     * @param  list<string>  $inactiveSections
     * @param  list<array{code: string, is_active: bool}>|null  $sectionLayout
     */
    public function __construct(
        public string $title,
        public ?string $subtitle,
        public array $sections,
        public array $sectionOrder,
        public array $inactiveSections,
        public ?array $sectionLayout,
    ) {}
}
