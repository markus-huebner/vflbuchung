$ErrorActionPreference = 'Stop'
$testDirectory = Join-Path (Split-Path $PSScriptRoot -Parent) 'tests'

# Poppler is only needed for testing, so it is installed in a throwaway container instead of the image.
docker compose run --rm --no-deps -T --volume "${testDirectory}:/var/www/app/tests:ro" web sh -c 'export DEBIAN_FRONTEND=noninteractive; apt-get update -qq && apt-get install -y -qq --no-install-recommends poppler-utils >/dev/null && php tests/cabin-calendar-pdf.php'
if ($LASTEXITCODE -ne 0) { throw 'Cabin calendar PDF checks failed.' }
