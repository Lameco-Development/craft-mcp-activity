# MCP Activity for Craft CMS

Logs the calls made on Craft CMS 5.12's native authenticated MCP server and shows them in the control panel.

Requires Craft CMS 5.12 or later and PHP 8.2 or later.

## Development

```bash
composer install
cp .env.example .env   # fill in a dedicated, empty test database and a security key
composer test          # Pest on craft-pest; installs Craft into the test database on the first run
composer check-cs      # ECS
composer phpstan       # PHPStan
```
