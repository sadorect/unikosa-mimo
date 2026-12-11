<?php

namespace App\Support;

use App\Models\Setting;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Server-side page metadata. Social crawlers (WhatsApp, Facebook, X, LinkedIn)
 * and most search bots read the first HTML response without running JavaScript,
 * so the tags have to be in the Blade shell, not only in the Vue pages.
 */
class Seo
{
    /** Components that may be indexed; everything else is member-only. */
    private const PUBLIC = [
        'Welcome', 'Blog/Index', 'Blog/Show', 'Transparency/Index',
        'Contact/Show', 'Legal/Show', 'Auth/ClaimProfile',
    ];

    public static function origin(): string
    {
        return rtrim((string) config('app.url'), '/');
    }

    public static function absolute(?string $url): ?string
    {
        if (blank($url)) {
            return null;
        }

        return preg_match('#^https?://#i', $url) ? $url : self::origin().'/'.ltrim($url, '/');
    }

    public static function siteName(): string
    {
        return (string) Setting::get('site_name', 'UNIKOSA');
    }

    public static function defaultImage(): string
    {
        $custom = Setting::get('og_image');
        if ($custom) {
            return self::absolute(Storage::disk(config('filesystems.media_disk'))->url($custom));
        }

        return self::origin().'/images/og-default.png';
    }

    public static function defaultDescription(): string
    {
        return self::siteName().' is the official global alumni network of the Unity Ikere Old Students\' Association — connecting graduates for events, mentorship, jobs, and giving back.';
    }

    /** @return array{title:string,description:string,image:string,type:string,robots:string,canonical:string,site:string,jsonLd:array<int,array>} */
    public static function forPage(array $page, ?string $path = null): array
    {
        $component = (string) ($page['component'] ?? '');
        $props = (array) ($page['props'] ?? []);
        $site = self::siteName();
        $path = '/'.ltrim($path ?? request()->path(), '/');
        $path = $path === '/' ? '' : $path;

        $title = $site;
        $description = self::defaultDescription();
        $image = self::defaultImage();
        $type = 'website';
        $jsonLd = [];

        switch ($component) {
            case 'Welcome':
                $title = "{$site} — Global Alumni Network";
                $jsonLd = [
                    [
                        '@context' => 'https://schema.org',
                        '@type' => 'Organization',
                        'name' => $site,
                        'alternateName' => 'Unity Ikere Old Students\' Association',
                        'url' => self::origin().'/',
                        'logo' => self::absolute(self::logoUrl()) ?? self::defaultImage(),
                        'sameAs' => self::socialLinks(),
                    ],
                    [
                        '@context' => 'https://schema.org',
                        '@type' => 'WebSite',
                        'name' => $site,
                        'url' => self::origin().'/',
                    ],
                ];
                break;
            case 'Blog/Index':
                $title = "Blog · {$site}";
                $description = "News, stories and updates from the {$site} alumni community.";
                break;
            case 'Blog/Show':
                $post = (array) ($props['post'] ?? []);
                $title = ($post['title'] ?? 'Blog')." · {$site}";
                $description = filled($post['excerpt'] ?? null)
                    ? $post['excerpt']
                    : 'Read "'.($post['title'] ?? 'this post').'" on the '.$site.' alumni blog.';
                $image = self::absolute($post['featured_image'] ?? null) ?? $image;
                $type = 'article';
                $jsonLd = [array_filter([
                    '@context' => 'https://schema.org',
                    '@type' => 'BlogPosting',
                    'headline' => $post['title'] ?? null,
                    'description' => self::clip($description),
                    'image' => [$image],
                    'datePublished' => $post['published_at'] ?? null,
                    'author' => isset($post['author']['name']) ? ['@type' => 'Person', 'name' => $post['author']['name']] : null,
                    'publisher' => ['@type' => 'Organization', 'name' => $site],
                    'mainEntityOfPage' => self::origin().$path,
                ])];
                break;
            case 'Transparency/Index':
                $title = "Financial Transparency · {$site}";
                $description = "Public summary of {$site} alumni association finances — total raised, contributors and active campaigns.";
                break;
            case 'Contact/Show':
                $title = "Contact Us · {$site}";
                $description = "Get in touch with the {$site} alumni association.";
                break;
            case 'Legal/Show':
                $title = (($props['title'] ?? 'Legal')." · {$site}");
                $description = ($props['title'] ?? 'Legal')." — {$site} Alumni Association.";
                break;
            case 'Auth/ClaimProfile':
                $title = "Claim your alumni profile · {$site}";
                $description = "Find your record in the {$site} alumni register and claim your profile.";
                break;
        }

        return [
            'title' => $title,
            'description' => self::clip($description),
            'image' => $image,
            'type' => $type,
            'robots' => in_array($component, self::PUBLIC, true) ? 'index, follow, max-image-preview:large' : 'noindex, nofollow',
            'canonical' => self::origin().$path,
            'site' => $site,
            'jsonLd' => $jsonLd,
        ];
    }

    private static function logoUrl(): ?string
    {
        $logo = Setting::get('logo_path');

        return $logo ? Storage::disk(config('filesystems.media_disk'))->url($logo) : null;
    }

    private static function socialLinks(): array
    {
        $links = [];
        foreach (['facebook', 'twitter', 'instagram', 'linkedin', 'youtube'] as $k) {
            $v = Setting::get("social_{$k}");
            if (filled($v) && preg_match('#^https?://#i', $v)) {
                $links[] = $v;
            }
        }

        return $links;
    }

    private static function clip(string $text, int $max = 200): string
    {
        return Str::limit(trim(preg_replace('/\s+/', ' ', strip_tags($text))), $max);
    }
}
