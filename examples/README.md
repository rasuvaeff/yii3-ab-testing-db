# Examples

Every script runs on its own: no server, no database, no configuration.

| Script | Shows | Needs a server? |
|---|---|---|
| `basic-usage.php` | An experiment from a draft to a stop: new weights leave a participant where they are, the switch works at once, the history tells who did it | No, SQLite in memory |

```bash
docker run --rm -v "$PWD":/app -w /app composer:2 php examples/basic-usage.php
```
