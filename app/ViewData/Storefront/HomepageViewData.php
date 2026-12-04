<?php

namespace App\ViewData\Storefront;

use App\Services\Seo\SeoData;

final readonly class HomepageViewData
{
    /**
     * @param  array<string, array{title:?string}>  $sections
     * @param  list<array{title:string,cover_url:string,items:list<array{type:string,media_url:string,alt:string,duration_ms:?int,cta_label:?string,cta_url:?string,open_in_new_tab:bool}>}>  $stories
     * @param  list<array{desktop_url:string,mobile_url:string,alt:string,link_url:?string,open_in_new_tab:bool}>  $banners
     * @param  list<array{code:string,title:string,title_lines:list<string>,url:string,modifier:string,layers:list<array{src:string,class:string}>}>  $categoryCards
     * @param  list<array{code:string,prefix:?string,value:string,suffix:?string,text:string,icon:string}>  $metrics
     * @param  list<array{title:string,slug:string}>  $vehicleMakes
     */
    public function __construct(
        public array $sections,
        public array $stories,
        public array $banners,
        public array $categoryCards,
        public array $metrics,
        public array $vehicleMakes,
        public SeoData $seo,
    ) {}
}
