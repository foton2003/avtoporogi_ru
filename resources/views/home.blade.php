@extends('layouts.app')

@section('content')
    <h1 class="visually-hidden">{{ $storefront->storeName ?? 'Автопороги.ру' }} — кузовные пороги и арки</h1>

    @foreach ($pageData->sections as $code => $section)
        @switch($code)
            @case(\App\Enums\HomepageSectionCode::Stories->value)
                @if ($pageData->stories !== [])
                    <x-hero-circles :items="$pageData->stories" />
                @endif
                @break
            @case(\App\Enums\HomepageSectionCode::Banners->value)
                @if ($pageData->banners !== [])
                    <x-homepage-banners :items="$pageData->banners" />
                @endif
                @break
            @case(\App\Enums\HomepageSectionCode::VehicleSearch->value)
                <x-search :title="$section['title']" :makes="$pageData->vehicleMakes" />
                @break
            @case(\App\Enums\HomepageSectionCode::CategoryCards->value)
                @if ($pageData->categoryCards !== [])
                    <x-categories :cards="$pageData->categoryCards" />
                @endif
                @break
            @case(\App\Enums\HomepageSectionCode::Reviews->value)
                <x-homepage-reviews :title="$section['title']" />
                @break
            @case(\App\Enums\HomepageSectionCode::AboutMetrics->value)
                @if ($pageData->metrics !== [])
                    <x-about :title="$section['title']" :metrics="$pageData->metrics" />
                @endif
                @break
        @endswitch
    @endforeach
@endsection
