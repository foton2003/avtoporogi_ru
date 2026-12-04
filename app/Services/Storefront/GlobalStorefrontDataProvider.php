<?php

namespace App\Services\Storefront;

use App\Enums\LegalDocumentCode;
use App\Enums\NavigationLinkType;
use App\Enums\NavigationZone;
use App\Models\HomepageSection;
use App\Models\LegalDocument;
use App\Models\ShopSetting;
use App\Models\SiteNavigationItem;
use App\ViewData\Storefront\GlobalStorefrontData;
use App\ViewData\Storefront\StorefrontLinkData;

final readonly class GlobalStorefrontDataProvider
{
    public function __construct(
        private StorefrontDestinationResolver $destinations,
    ) {}

    public function load(): GlobalStorefrontData
    {
        $settings = ShopSetting::query()
            ->where('singleton_key', ShopSetting::SINGLETON_KEY)
            ->first([
                'store_name',
                'phone_display',
                'phone_href',
                'phone_caption',
                'public_email',
                'work_hours',
                'legal_name',
                'inn',
                'ogrn',
                'legal_address',
                'vk_url',
                'telegram_url',
                'max_url',
                'footer_copyright',
                'footer_disclaimer',
            ]);

        $navigation = collect(NavigationZone::cases())
            ->mapWithKeys(fn (NavigationZone $zone): array => [$zone->value => []])
            ->all();

        $items = SiteNavigationItem::query()
            ->where('is_active', true)
            ->where('zone', '!=', NavigationZone::FooterDocuments->value)
            ->ordered()
            ->get([
                'zone',
                'title',
                'link_type',
                'route_name',
                'url',
                'open_in_new_tab',
            ]);

        $legalDocuments = LegalDocument::query()
            ->whereIn('code', array_map(fn ($code): string => $code->value, LegalDocumentCode::cases()))
            ->published()
            ->orderBy('id')
            ->get(['code', 'title', 'body', 'is_active', 'content_type', 'pdf_path'])
            ->filter(fn (LegalDocument $document): bool => $document->publicDestination() !== null)
            ->mapWithKeys(function (LegalDocument $document): array {
                return [$document->code->value => new StorefrontLinkData(
                    title: $document->title,
                    url: $document->publicDestination(),
                )];
            })
            ->all();

        $phoneDisplay = $this->nullable($settings?->phone_display);
        $phoneHref = $this->phoneHref($settings?->phone_href);
        $email = $this->email($settings?->public_email);
        $socials = [];

        foreach ([
            ['code' => 'vk', 'label' => 'ВКонтакте', 'url' => $settings?->vk_url],
            ['code' => 'telegram', 'label' => 'Telegram', 'url' => $settings?->telegram_url],
            ['code' => 'max', 'label' => 'MAX', 'url' => $settings?->max_url],
        ] as $social) {
            $url = $this->destinations->safeExternalUrl($social['url']);

            if ($url !== null) {
                $socials[] = ['code' => $social['code'], 'label' => $social['label'], 'url' => $url];
            }
        }

        $homepageSections = HomepageSection::query()->active()->ordered()->get(['code', 'title'])
            ->mapWithKeys(fn (HomepageSection $section): array => [
                $section->code->value => ['title' => app(StorefrontTextPresenter::class)->plain($section->title)],
            ])->all();

        foreach ($items as $item) {
            if ($item->link_type === NavigationLinkType::Anchor) {
                if ($item->url === '#homepage-reviews' && ! isset($homepageSections['reviews'])) {
                    continue;
                }

                if ($item->url === '#footer-contacts' && ! ($phoneHref || $email || $socials !== [] || $this->nullable($settings?->work_hours))) {
                    continue;
                }
            }

            $link = $this->destinations->resolve(
                title: (string) $item->title,
                type: $item->link_type,
                routeName: $item->route_name,
                url: $item->url,
                openInNewTab: (bool) $item->open_in_new_tab,
            );

            if (! $link instanceof StorefrontLinkData) {
                continue;
            }

            $navigation[$item->zone->value][] = $link;
        }

        $legalName = $this->nullable($settings?->legal_name);
        $inn = $this->nullable($settings?->inn);
        $ogrn = $this->nullable($settings?->ogrn);
        $legalAddress = $this->nullable($settings?->legal_address);
        $requisites = [];

        foreach ([
            ['label' => 'Юридическое наименование', 'value' => $legalName],
            ['label' => 'ИНН', 'value' => $inn],
            ['label' => 'ОГРН', 'value' => $ogrn],
            ['label' => 'Юридический адрес', 'value' => $legalAddress],
        ] as $requisite) {
            if ($requisite['value'] !== null) {
                $requisites[] = ['label' => $requisite['label'], 'value' => $requisite['value']];
            }
        }

        return new GlobalStorefrontData(
            storeName: $this->nullable($settings?->store_name) ?? 'AVTOPOROGI.ru',
            phoneDisplay: $phoneDisplay,
            phoneUrl: $phoneHref === null ? null : 'tel:'.$phoneHref,
            phoneCaption: $this->nullable($settings?->phone_caption),
            publicEmail: $email,
            emailUrl: $email === null ? null : 'mailto:'.$email,
            workHours: $this->nullable($settings?->work_hours),
            legalName: $legalName,
            inn: $inn,
            ogrn: $ogrn,
            legalAddress: $legalAddress,
            footerCopyright: $this->nullable($settings?->footer_copyright),
            footerDisclaimer: $this->nullable($settings?->footer_disclaimer),
            navigation: $navigation,
            legalDocuments: array_values($legalDocuments),
            legalDocumentUrls: array_map(fn (StorefrontLinkData $link): string => $link->url, $legalDocuments),
            socials: $socials,
            requisites: $requisites,
            homepageSections: $homepageSections,
        );
    }

    private function nullable(mixed $value): ?string
    {
        $value = is_scalar($value) ? trim((string) $value) : '';

        return $value === '' ? null : $value;
    }

    private function phoneHref(mixed $value): ?string
    {
        $value = $this->nullable($value);

        if ($value === null || preg_match('/^\+?\d{10,15}$/', $value) !== 1) {
            return null;
        }

        return $value;
    }

    private function email(mixed $value): ?string
    {
        $value = $this->nullable($value);

        if ($value === null || filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
            return null;
        }

        return mb_strtolower($value);
    }
}
