# Routsy AdManager Plugin

Advertisement management for Routsy Framework.

## Features
- Ad zones: header, sidebar, in-content, footer, popup
- HTML and image ad types
- Impression + click tracking with CTR metrics
- Weighted ad rotation
- Campaign scheduling (start/end dates)
- Impression limits (auto-pause)
- Admin dashboard at `/admin/ads`

## Install
```bash
php bin/routsy install:plugin routsy/plugin-ads
```

## Usage
```php
// In your template:
app()->plugins()->fire('ads.render', 'sidebar');

// Or via hook in any view:
echo app()->plugins()->filter('ads.render', '', 'header');
```
