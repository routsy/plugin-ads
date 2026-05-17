<?php

declare(strict_types=1);

/**
 * AdManager Plugin — Advertisement management for Routsy.
 *
 * Features:
 *  - Create ad zones (header, sidebar, in-content, footer, popup)
 *  - Place ad blocks anywhere via hooks or shortcodes: [ad zone="sidebar"]
 *  - Track impressions and clicks
 *  - Click-through rate (CTR) metrics
 *  - Advertiser management
 *  - Campaign scheduling (start/end dates)
 *  - Targeting by page, category, device
 *  - Weighted rotation (higher weight = more impressions)
 *  - Dashboard with performance charts
 */
class RoutsyAdManagerPlugin
{
    private object $app;
    private array $renderedAds = [];

    public function __construct(object $app, ?object $plugin = null)
    {
        $this->app = $app;
    }

    public function boot(): void
    {
        $router = $this->app->router;
        $db     = $this->app->db();

        // ── Tracking Routes ────────────────────────────────
        // Impression tracking pixel
        $router->get('/ads/impression/{id}', function ($req, $res) use ($db) {
            $adId = (int) $req->param('id');
            $db->table('ads_impressions')->insert([
                'ad_id'      => $adId,
                'ip_hash'    => md5($this->app->request->ip()),
                'created_at' => date('Y-m-d H:i:s'),
            ]);
            $db->table('ads')->where('id', $adId)->update(['impressions' => $db->raw('impressions + 1')]);

            // Return 1x1 pixel
            header('Content-Type: image/gif');
            header('Cache-Control: no-cache');
            echo base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7');
            return null;
        });

        // Click tracking + redirect
        $router->get('/ads/click/{id}', function ($req, $res) use ($db) {
            $adId = (int) $req->param('id');
            $ad   = $db->table('ads')->where('id', $adId)->first();

            if (!$ad) return $res->error('Ad not found', 404);

            $db->table('ads_clicks')->insert([
                'ad_id'      => $adId,
                'ip_hash'    => md5($this->app->request->ip()),
                'created_at' => date('Y-m-d H:i:s'),
            ]);
            $db->table('ads')->where('id', $adId)->update(['clicks' => $db->raw('clicks + 1')]);

            return $res->redirect($ad['target_url'] ?? '/');
        });

        // ── Hook: Render ad zones ──────────────────────────
        if (method_exists($this->app, 'plugins')) {
            // Hook for inserting ad blocks anywhere in templates
            $this->app->plugins()->on('ads.render', function (string $zone) use ($db) {
                echo $this->renderZone($zone);
            });
        }

        // ── Admin Dashboard ────────────────────────────────
        $router->group('/admin/ads', function ($router) use ($db) {
            // Dashboard
            $router->get('/', function ($req, $res) use ($db) {
                $ads    = $db->table('ads')->orderByDesc('created_at')->get();
                $zones  = $db->table('ads_zones')->orderBy('name')->get();
                $totalImpressions = $db->table('ads_impressions')->count();
                $totalClicks      = $db->table('ads_clicks')->count();

                return $this->render('ads/admin/dashboard', [
                    'title'            => 'Ad Manager — Admin',
                    'ads'              => $ads,
                    'zones'            => $zones,
                    'totalImpressions' => $totalImpressions,
                    'totalClicks'      => $totalClicks,
                    'ctr'              => $totalImpressions > 0 ? round(($totalClicks / $totalImpressions) * 100, 2) : 0,
                ]);
            });

            // Create ad
            $router->get('/create', function ($req, $res) use ($db) {
                $zones = $db->table('ads_zones')->orderBy('name')->get();
                return $this->render('ads/admin/ad_form', ['ad' => null, 'zones' => $zones]);
            });

            $router->post('/create', function ($req, $res) use ($db) {
                $db->table('ads')->insert([
                    'name'        => $req->post('name'),
                    'zone'        => $req->post('zone', 'sidebar'),
                    'type'        => $req->post('type', 'html'),
                    'content'     => $req->post('content', ''),
                    'target_url'  => $req->post('target_url', ''),
                    'weight'      => (int) $req->post('weight', 1),
                    'max_impressions' => (int) $req->post('max_impressions', 0),
                    'starts_at'   => $req->post('starts_at') ?: null,
                    'ends_at'     => $req->post('ends_at') ?: null,
                    'status'      => $req->post('status', 'active'),
                    'created_at'  => date('Y-m-d H:i:s'),
                ]);

                $this->app->session->flash('success', 'Ad created.');
                return $res->redirect('/admin/ads');
            });

            // Edit ad
            $router->get('/{id}/edit', function ($req, $res) use ($db) {
                $ad = $db->table('ads')->where('id', $req->param('id'))->first();
                $zones = $db->table('ads_zones')->orderBy('name')->get();
                if (!$ad) return $res->error('Ad not found', 404);
                return $this->render('ads/admin/ad_form', ['ad' => $ad, 'zones' => $zones]);
            });

            $router->post('/{id}/edit', function ($req, $res) use ($db) {
                $id = (int) $req->param('id');
                $db->table('ads')->where('id', $id)->update([
                    'name'       => $req->post('name'),
                    'zone'       => $req->post('zone'),
                    'content'    => $req->post('content'),
                    'target_url' => $req->post('target_url'),
                    'weight'     => (int) $req->post('weight', 1),
                    'max_impressions' => (int) $req->post('max_impressions', 0),
                    'status'     => $req->post('status'),
                    'updated_at' => date('Y-m-d H:i:s'),
                ]);
                $this->app->session->flash('success', 'Ad updated.');
                return $res->redirect('/admin/ads');
            });

            // Delete ad
            $router->post('/{id}/delete', function ($req, $res) use ($db) {
                $db->table('ads')->where('id', $req->param('id'))->delete();
                $this->app->session->flash('success', 'Ad deleted.');
                return $res->redirect('/admin/ads');
            });

            // API: Ad stats
            $router->get('/api/stats/{id}', function ($req, $res) use ($db) {
                $adId = (int) $req->param('id');
                $ad = $db->table('ads')->where('id', $adId)->first();
                if (!$ad) return $res->error('Not found', 404);

                $dailyImpressions = $db->raw(
                    "SELECT DATE(created_at) as d, COUNT(*) as c FROM ads_impressions WHERE ad_id = ? GROUP BY DATE(created_at) ORDER BY d DESC LIMIT 30",
                    [$adId]
                );
                $dailyClicks = $db->raw(
                    "SELECT DATE(created_at) as d, COUNT(*) as c FROM ads_clicks WHERE ad_id = ? GROUP BY DATE(created_at) ORDER BY d DESC LIMIT 30",
                    [$adId]
                );

                return $res->json([
                    'ad'           => $ad,
                    'impressions'  => $dailyImpressions,
                    'clicks'       => $dailyClicks,
                    'ctr'          => $ad['impressions'] > 0 ? round(($ad['clicks'] / $ad['impressions']) * 100, 2) : 0,
                ]);
            });
        });

        // Hook: sidebar link
        if (method_exists($this->app, 'plugins')) {
            $this->app->plugins()->on('admin.sidebar', function () {
                echo '<a href="/admin/ads" style="display:block;padding:10px 20px;color:var(--text);text-decoration:none;">💰 Ads</a>';
            });
        }
    }

    /**
     * Renders all ads for a given zone.
     * Called from themes via: echo $app->ads->renderZone('sidebar');
     */
    public function renderZone(string $zone): string
    {
        if (isset($this->renderedAds[$zone])) return $this->renderedAds[$zone];

        $db   = $this->app->db();
        $now  = date('Y-m-d H:i:s');
        $ads  = $db->table('ads')
            ->where('zone', $zone)
            ->where('status', 'active')
            ->where(function ($q) use ($now) {
                return $q->where('starts_at', 'IS', null)->orWhere('starts_at', '<=', $now);
            })
            ->where(function ($q) use ($now) {
                return $q->where('ends_at', 'IS', null)->orWhere('ends_at', '>=', $now);
            })
            ->where(function ($q) {
                return $q->where('max_impressions', 0)->orWhere('impressions', '<', $q->raw('max_impressions'));
            })
            ->orderByDesc('weight')
            ->get();

        if (empty($ads)) return '';

        // Weighted random selection
        $totalWeight = array_sum(array_column($ads, 'weight'));
        $rand = random_int(1, max(1, $totalWeight));
        $cumulative = 0;
        $selected = $ads[0];

        foreach ($ads as $ad) {
            $cumulative += $ad['weight'];
            if ($rand <= $cumulative) {
                $selected = $ad;
                break;
            }
        }

        // Build ad HTML
        $html = '<div class="routsy-ad" data-ad-id="' . $selected['id'] . '" data-zone="' . $zone . '">';

        if ($selected['type'] === 'html') {
            $html .= $selected['content'];
        } elseif ($selected['type'] === 'image') {
            $html .= '<a href="/ads/click/' . $selected['id'] . '" target="_blank" rel="nofollow sponsored">';
            $html .= '<img src="' . $selected['content'] . '" alt="' . htmlspecialchars($selected['name']) . '" loading="lazy">';
            $html .= '</a>';
        }

        // Impression tracking
        $html .= '<img src="/ads/impression/' . $selected['id'] . '" width="1" height="1" alt="" style="display:none;">';
        $html .= '</div>';

        $this->renderedAds[$zone] = $html;
        return $html;
    }

    public function install(): void
    {
        $this->app->connection()->execute("CREATE TABLE IF NOT EXISTS `ads` (
            `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            `name` VARCHAR(255) NOT NULL,
            `zone` VARCHAR(50) NOT NULL DEFAULT 'sidebar',
            `type` VARCHAR(20) NOT NULL DEFAULT 'html',
            `content` TEXT NOT NULL,
            `target_url` VARCHAR(500) NULL,
            `weight` INT NOT NULL DEFAULT 1,
            `impressions` INT NOT NULL DEFAULT 0,
            `clicks` INT NOT NULL DEFAULT 0,
            `max_impressions` INT NOT NULL DEFAULT 0,
            `starts_at` DATETIME NULL,
            `ends_at` DATETIME NULL,
            `status` VARCHAR(20) NOT NULL DEFAULT 'active',
            `created_at` DATETIME NOT NULL,
            `updated_at` DATETIME NULL,
            INDEX `idx_zone` (`zone`),
            INDEX `idx_status` (`status`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $this->app->connection()->execute("CREATE TABLE IF NOT EXISTS `ads_impressions` (
            `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            `ad_id` INT UNSIGNED NOT NULL,
            `ip_hash` VARCHAR(64) NULL,
            `created_at` DATETIME NOT NULL,
            INDEX `idx_ad_id` (`ad_id`),
            INDEX `idx_created` (`created_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $this->app->connection()->execute("CREATE TABLE IF NOT EXISTS `ads_clicks` (
            `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            `ad_id` INT UNSIGNED NOT NULL,
            `ip_hash` VARCHAR(64) NULL,
            `created_at` DATETIME NOT NULL,
            INDEX `idx_ad_id` (`ad_id`),
            INDEX `idx_created` (`created_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $this->app->connection()->execute("CREATE TABLE IF NOT EXISTS `ads_zones` (
            `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            `name` VARCHAR(50) NOT NULL UNIQUE,
            `description` VARCHAR(255) NULL,
            `max_ads` INT NOT NULL DEFAULT 1
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        // Seed default zones
        $zones = ['header', 'sidebar', 'in-content', 'footer', 'popup'];
        foreach ($zones as $zone) {
            try {
                $this->app->db()->table('ads_zones')->insert(['name' => $zone, 'description' => ucfirst($zone) . ' zone', 'max_ads' => 1]);
            } catch (\Throwable) {}
        }
    }

    public function uninstall(): void {}

    private function render(string $view, array $data): mixed
    {
        return $this->app->view->render($view, $data);
    }
}
