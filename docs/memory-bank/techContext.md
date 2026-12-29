# Tech Context

## Stack
- PHP `>=8.4`
- WordPress `7.2`
- Bedrock
- WP-CLI
- `@wordpress/scripts`
- Tailwind CSS
- PostCSS
- Sass
- Stylelint
- Prism.js
- Pest
- Pint

## Structure
- environment configuration: `.env`, `.env.example`, `config/application.php`
- content root: `web/app`
- custom theme: `web/app/themes/proger-blog`
- deep technical doc: `docs/technical/architecture.md`

## Commands
- repository:
  - `composer install`
  - `composer lint`
  - `composer test`
- theme:
  - `npm ci`
  - `npm run build`
  - `npm run start`
  - `npm run sync:tokens`
  - `npm run sync:tokens:check`
  - `npm run lint:js`
  - `npm run lint:css`

## Constraints
- the theme requires compiled `build/` assets
- `theme.json` and `src/styles/tokens-root.css` are generated from tokens
- runtime presentation depends on Google Fonts; Prism is self-hosted in `build/vendor/prism`

## Integrations
- installed plugins: `cyrlitera`, `wordpress-seo`, `wp-super-cache`, and `two-factor` as a must-use plugin
- `autoptimize` and `wp-optimize` were removed as redundant (DL-006); the theme keeps an inert `autoptimize` exclusion filter
- production: `docker-compose.prod.yml`, hardening described in `docs/security/hardening.md`
- design tokens originate from a Stitch export workflow at development time
