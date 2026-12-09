# Dynamic Filters

**Dynamic Filters** is a WordPress plugin for WooCommerce that lets store administrators configure product filters by product category and attribute.

The plugin uses WooCommerce global product attributes and category-to-attribute mappings to present relevant filter groups on product category archives.

![WordPress](https://img.shields.io/badge/WordPress-Plugin-21759B?logo=wordpress&logoColor=white)
![WooCommerce](https://img.shields.io/badge/WooCommerce-Extension-96588A?logo=woocommerce&logoColor=white)

## Features

- Configure which global product attributes are available as filters for each product category.
- Set the display order of mapped attributes.
- Render filter groups for the current product category.
- Support multiple selected terms for an attribute through URL query parameters.
- Display active filters with links to remove individual selections.
- Display mapped product attributes as chips on product pages.
- Provide both a shortcode-based integration and a WooCommerce filter widget.

**Frontend behavior:** selecting a filter updates the URL and reloads the page to show matching products. The current frontend does not perform AJAX filtering. An AJAX handler class remains in the codebase, but the current bootstrap does not instantiate it and the frontend JavaScript keeps AJAX filtering disabled.

## Requirements and declared compatibility

The main plugin file currently declares:

- WordPress 6.0 or later.
- PHP 8.0 or later.
- WooCommerce 7.0 or later.
- WooCommerce tested up to 9.0.

These are the plugin header declarations, not a claim that every newer WordPress, PHP, WooCommerce, theme, or extension combination has been tested. Verify compatibility in a staging environment before production use.

## Installation

1. Download or clone this repository.
2. Copy the plugin directory into wp-content/plugins/.
3. Activate **Dynamic Filters** from the WordPress administration panel.
4. Open **WooCommerce → Dynamic Filters** (the plugin's filter-mapping screen).
5. Create a mapping for each product category and select the global attributes that should be available as filters.
6. Add the **PolyCor Dynamic Filters** widget to a suitable widget area, or place the relevant shortcode in a page or template.
7. Test the results with the actual products, attributes, and active theme.

## Display options

### Widget

The **PolyCor Dynamic Filters** widget displays the configured filter groups and active selections on product category archives. It does not render on other page types.

### Shortcodes

Use the shortcode that matches the content you want to display:

| Shortcode | Purpose |
| --- | --- |
| [polycor_filter_groups] | Displays filter groups configured for the current product category. |
| [polycor_filter_groups category_id="23"] | Displays filter groups for a specific product category ID. Replace 23 with the actual category ID. |
| [polycor_active_filters] | Displays the filters currently selected in the URL. |
| [polycor_dynamic_chips] | Displays mapped product attributes as chips on a product page. |

The filter-groups shortcode also accepts:

- layout: vertical or horizontal.
- show_count: yes or no.
- style: checkboxes or buttons.

Example:

    [polycor_filter_groups layout="vertical" show_count="yes" style="checkboxes"]

The shortcodes retain the historical polycor_ prefix for compatibility with the existing implementation.

## Data storage and uninstall behavior

Category-to-attribute mappings are stored in a dedicated database table. They are configuration data, not temporary cache.

**Important:** deleting the plugin through WordPress runs its uninstall routine, which drops the mappings table and deletes plugin options and transients. This is destructive to the plugin's saved mappings; export or record them before uninstalling if you may need them later. The uninstall routine does not flush the WordPress object cache globally.

Review the uninstall behavior carefully on a staging copy before removing the plugin from a production store.

## Validation checklist

Before deploying a change, verify:

- [ ] The plugin activates with WooCommerce enabled.
- [ ] The administration screen loads and category mappings can be created, edited, reordered, and removed.
- [ ] The widget displays only on product category archives with configured mappings.
- [ ] Each shortcode renders its documented output.
- [ ] Single and multiple attribute selections return the expected products after page reload.
- [ ] Active-filter removal and clear-all links behave as expected.
- [ ] Empty results and unusual filter combinations are handled correctly.
- [ ] The interface remains usable on mobile and with keyboard navigation.
- [ ] The plugin works with the active theme and other catalog-related extensions.
- [ ] Uninstall behavior is understood and any required mapping data has been backed up.

## Automated tests

The repository includes standalone PHP regression tests for the URL and query logic:

```bash
php tests/test-filter-query-parsing.php
php tests/test-query-composition.php
php tests/test-active-filter-selections.php
php tests/test-attribute-count-batching.php
php tests/test-attribute-count-cache-invalidation.php
```

The GitHub Actions workflow runs these tests alongside PHP syntax validation on PHP 8.0–8.4 for pushes to `main` and pull requests.

These tests use small WordPress/WooCommerce test doubles to isolate specific behaviors. They are not a substitute for integration testing in a real WordPress installation with WooCommerce enabled. Before a release, also validate product-category archives, filter links, active-filter removal, product visibility and stock settings, and compatibility with the active theme and catalog extensions on staging.

## Development principles

Keep changes focused and reviewable. Separate interface changes from filtering logic, preserve existing compatibility contracts, and avoid claiming performance, security, or compatibility improvements without evidence.

The codebase retains historical PolyCor identifiers in its database table, widget ID, shortcodes, hooks, and internal classes. These identifiers may be referenced by existing sites and should not be renamed casually.

## License

No explicit license file is currently included in this repository. Contact the repository owner before reusing or redistributing the code.
