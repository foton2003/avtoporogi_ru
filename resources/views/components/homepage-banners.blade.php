@props(['items' => []])

@if ($items !== [])
    <section class="homepage-banners section" aria-label="Акции и предложения" data-homepage-banners>
        <div class="container">
            <div class="homepage-banners__swiper swiper" data-homepage-banners-swiper>
                <div class="swiper-wrapper">
                    @foreach ($items as $index => $item)
                        <div class="swiper-slide homepage-banners__slide">
                            @if ($item['link_url'])
                                <a class="homepage-banners__media" href="{{ $item['link_url'] }}"
                                    @if ($item['open_in_new_tab']) target="_blank" rel="noopener noreferrer" @endif
                                    aria-label="{{ $item['alt'] !== '' ? $item['alt'] : 'Перейти к предложению' }}">
                            @else
                                <div class="homepage-banners__media">
                            @endif
                                <picture>
                                    <source media="(max-width: 767px)" srcset="{{ $item['mobile_url'] }}">
                                    <img src="{{ $item['desktop_url'] }}" alt="{{ $item['alt'] }}"
                                        @if ($index === 0) fetchpriority="high" loading="eager" @else loading="lazy" @endif>
                                </picture>
                            @if ($item['link_url'])
                                </a>
                            @else
                                </div>
                            @endif
                        </div>
                    @endforeach
                </div>
            </div>

            @if (count($items) > 1)
                <div class="homepage-banners__pagination" role="group" aria-label="Переключение баннеров" data-banner-pagination></div>
            @endif
        </div>
    </section>
@endif
