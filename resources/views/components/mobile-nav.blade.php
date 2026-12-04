@props(['storefront' => null])

<nav class="mobile-nav" aria-label="Нижняя навигация">
    <a href="{{ route('home') }}" class="mobile-nav__item" @if (request()->routeIs('home')) aria-current="page" @endif>
        <img src="/img/mobile-nav/home.svg" alt="" class="mobile-nav__icon" aria-hidden="true">
        <span class="mobile-nav__label">Главная</span>
    </a>
    <a href="{{ route('catalog.index') }}" class="mobile-nav__item" @if (request()->routeIs('catalog.index')) aria-current="page" @elseif (request()->routeIs('catalog.*', 'products.show')) aria-current="location" @endif>
        <img src="/img/mobile-nav/catalog.svg" alt="" class="mobile-nav__icon" aria-hidden="true">
        <span class="mobile-nav__label">Каталог</span>
    </a>
    @if ($storefront?->phoneUrl)
        <a href="{{ $storefront->phoneUrl }}" class="mobile-nav__item">
            <img src="/img/mobile-nav/phone.svg" alt="" class="mobile-nav__icon" aria-hidden="true">
            <span class="mobile-nav__label">Позвонить</span>
        </a>
    @endif
</nav>
