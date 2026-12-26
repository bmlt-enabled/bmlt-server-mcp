<?php

namespace App\Console\Commands;

use App\Http\Middleware\LogMcpRequests;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Summarise the /mcp access log written by {@see LogMcpRequests}.
 *
 * The raw logs are mostly noise: MCP registry crawlers, "scoring" services and
 * liveness monitors that connect but never call a tool. This command separates
 * that noise from real usage so you can answer "who is actually using this?"
 * without a pile of grep one-liners (and without jq, which shared hosts lack).
 *
 * Clients are bucketed into three types:
 *   - assistant: known AI user agents (Claude, ChatGPT, …) — genuine human use.
 *   - generic:   unlabelled HTTP clients (python-requests, node, …) — real
 *                integrations or harvesters; the interesting unknowns.
 *   - bot:       self-identifying crawlers/probes/monitors (UA contains a
 *                "(+https://…)" contact tag or a probe/monitor keyword).
 *
 * Examples:
 *   php artisan mcp:stats                 # last 30 days
 *   php artisan mcp:stats --days=7
 *   php artisan mcp:stats --since=2026-10-01 --until=2026-10-31
 *   php artisan mcp:stats --all           # include bots in the client tables
 *   php artisan mcp:stats --json          # machine-readable (cron / email)
 */
class McpStatsCommand extends Command
{
    protected $signature = 'mcp:stats
        {--days=30 : How many days back to include (ignored when --since is set)}
        {--since= : Start date YYYY-MM-DD (overrides --days)}
        {--until= : End date YYYY-MM-DD (default: today)}
        {--limit=15 : Rows per top-N table}
        {--all : Include bot/probe clients in the client and IP tables}
        {--json : Emit a machine-readable JSON report instead of tables}
        {--path= : Log directory to read (default: storage/logs)}';

    protected $description = 'Summarise who is using the MCP server, filtering out registry/monitor bot noise.';

    /** Known AI assistant user agents (prefix match, case-insensitive). */
    private const ASSISTANT_PREFIXES = [
        'claude-user', 'claude ', 'claude/', 'anthropic',
        'chatgpt-user', 'chatgpt ', 'oai-', 'openai',
        'perplexity', 'gemini', 'googleother', 'google-extended',
        'cursor', 'cline', 'continue', 'windsurf', 'copilot',
    ];

    /**
     * Substring markers of a crawler/probe/monitor UA (no word boundaries, so
     * they also match camelCase names like "MCPScoringEngine"). Checked only
     * after the assistant allowlist, so genuine AI clients are never caught.
     */
    private const BOT_KEYWORDS = '/(bot|probe|prober|crawler|spider|monitor|collector|liveness|harvest|discover|sentinel|mcpbeat|readiness|census|audit|scan|registry|uptime|healthcheck|reliability|sonar|benchmark|scor)/i';

    public function handle(): int
    {
        $dir = rtrim((string) ($this->option('path') ?: storage_path('logs')), '/');
        [$since, $until] = $this->window();

        $files = $this->logFiles($dir, $since, $until);
        if ($files === []) {
            $this->warn("No mcp-*.log files found in {$dir} for {$since}..{$until}.");

            return self::FAILURE;
        }

        $data = $this->aggregate($files);
        if ($data['requests'] === 0) {
            $this->warn('No parseable MCP log lines in the selected window.');

            return self::FAILURE;
        }

        if ($this->option('json')) {
            $this->line($this->toJson($since, $until, $data));

            return self::SUCCESS;
        }

        $this->render($since, $until, $data);

        return self::SUCCESS;
    }

    /** @return array{0:string,1:string} [since, until] as Y-m-d strings. */
    private function window(): array
    {
        $until = $this->option('until')
            ? CarbonImmutable::parse((string) $this->option('until'))
            : CarbonImmutable::today();

        if ($this->option('since')) {
            $since = CarbonImmutable::parse((string) $this->option('since'));
        } else {
            $days = max(1, (int) $this->option('days'));
            $since = $until->subDays($days - 1);
        }

        return [$since->format('Y-m-d'), $until->format('Y-m-d')];
    }

    /**
     * Daily log files whose date (from the mcp-YYYY-MM-DD.log name) falls in
     * the window. Date strings compare lexicographically as chronologically.
     *
     * @return list<string>
     */
    private function logFiles(string $dir, string $since, string $until): array
    {
        $files = [];
        foreach (glob("{$dir}/mcp-*.log") ?: [] as $path) {
            if (preg_match('/mcp-(\d{4}-\d{2}-\d{2})\.log$/', $path, $m)
                && $m[1] >= $since && $m[1] <= $until) {
                $files[] = $path;
            }
        }
        sort($files);

        return $files;
    }

    /**
     * Stream the files once, accumulating every metric we report.
     *
     * @param  list<string>  $files
     * @return array<string,mixed>
     */
    private function aggregate(array $files): array
    {
        $methods = $tools = $clients = $ips = $assistantDaily = [];
        $byType = [
            'assistant' => ['requests' => 0, 'tool_calls' => 0, 'ips' => []],
            'generic' => ['requests' => 0, 'tool_calls' => 0, 'ips' => []],
            'bot' => ['requests' => 0, 'tool_calls' => 0, 'ips' => []],
        ];
        $requests = $toolCalls = $errors = $msCount = $msSum = $msMax = 0;

        foreach ($files as $path) {
            $fh = @fopen($path, 'r');
            if ($fh === false) {
                $this->warn("Could not read {$path}");

                continue;
            }

            while (($line = fgets($fh)) !== false) {
                $row = $this->parseLine($line);
                if ($row === null) {
                    continue;
                }

                $requests++;
                $ua = (string) ($row['ua'] ?? '');
                $ip = (string) ($row['ip'] ?? '');
                $type = $this->classify($ua);
                $method = (string) ($row['method'] ?? '');
                $tool = (string) ($row['tool'] ?? '');
                $status = (int) ($row['status'] ?? 0);

                if ($method !== '') {
                    $methods[$method] = ($methods[$method] ?? 0) + 1;
                }
                if ($status !== 0 && ($status < 200 || $status >= 300)) {
                    $errors++;
                }
                if (isset($row['ms'])) {
                    $ms = (int) $row['ms'];
                    $msCount++;
                    $msSum += $ms;
                    $msMax = max($msMax, $ms);
                }

                $byType[$type]['requests']++;
                if ($ip !== '') {
                    $byType[$type]['ips'][$ip] = true;
                }

                $client = &$clients[$ua];
                $client['type'] ??= $type;
                $client['requests'] = ($client['requests'] ?? 0) + 1;
                $client['tool_calls'] ??= 0;
                $client['ips'][$ip] = true;
                $client['tools'] ??= [];
                unset($client);

                $isToolCall = $method === 'tools/call' && $tool !== '';
                if ($isToolCall) {
                    $toolCalls++;
                    $tools[$tool] = ($tools[$tool] ?? 0) + 1;
                    $byType[$type]['tool_calls']++;
                    $clients[$ua]['tool_calls']++;
                    $clients[$ua]['tools'][$tool] = ($clients[$ua]['tools'][$tool] ?? 0) + 1;

                    $ips[$ip]['tool_calls'] = ($ips[$ip]['tool_calls'] ?? 0) + 1;
                    $ips[$ip]['type'] ??= $type;
                    $ips[$ip]['uas'][$ua] = true;

                    if ($type === 'assistant') {
                        $day = (string) $row['_date'];
                        $assistantDaily[$day] = ($assistantDaily[$day] ?? 0) + 1;
                    }
                }
            }
            fclose($fh);
        }

        ksort($assistantDaily);

        return compact(
            'requests', 'toolCalls', 'errors', 'msCount', 'msSum', 'msMax',
            'methods', 'tools', 'clients', 'ips', 'byType', 'assistantDaily',
        );
    }

    /**
     * Pull the logged context off one Monolog line:
     * `[Y-m-d H:i:s] chan.INFO: mcp {json} []` → the decoded json plus date/hour.
     *
     * @return array<string,mixed>|null
     */
    private function parseLine(string $line): ?array
    {
        if (! preg_match('/^\[(\d{4}-\d{2}-\d{2})[ T](\d{2}):/', $line, $m)) {
            return null;
        }
        $start = strpos($line, '{');
        $end = strrpos($line, '}');
        if ($start === false || $end === false || $end < $start) {
            return null;
        }
        $row = json_decode(substr($line, $start, $end - $start + 1), true);
        if (! is_array($row)) {
            return null;
        }
        $row['_date'] = $m[1];
        $row['_hour'] = $m[2];

        return $row;
    }

    private function classify(string $ua): string
    {
        $lower = strtolower(trim($ua));
        if ($lower === '') {
            return 'generic';
        }
        foreach (self::ASSISTANT_PREFIXES as $prefix) {
            if (str_starts_with($lower, $prefix)) {
                return 'assistant';
            }
        }
        // Crawlers follow the robots convention of a "(+contact)" tag — a URL
        // or email in parentheses; real app clients never put one in their UA.
        if (str_contains($lower, '(+')) {
            return 'bot';
        }
        if (preg_match(self::BOT_KEYWORDS, $lower)) {
            return 'bot';
        }

        return 'generic';
    }

    private function render(string $since, string $until, array $d): void
    {
        $limit = max(1, (int) $this->option('limit'));
        $includeBots = (bool) $this->option('all');
        $avgMs = $d['msCount'] > 0 ? (int) round($d['msSum'] / $d['msCount']) : 0;

        $this->newLine();
        $this->info("MCP usage  {$since} .. {$until}");
        $this->line(sprintf(
            '  %s requests · %s tool calls · %d unique IPs · %d errors · avg %dms (max %dms)',
            number_format($d['requests']),
            number_format($d['toolCalls']),
            count($this->allIps($d['clients'])),
            $d['errors'],
            $avgMs,
            $d['msMax'],
        ));

        $this->section('Traffic by client type');
        $typeRows = [];
        foreach (['assistant', 'generic', 'bot'] as $type) {
            $t = $d['byType'][$type];
            $typeRows[] = [
                $type,
                number_format($t['requests']),
                number_format($t['tool_calls']),
                number_format(count($t['ips'])),
            ];
        }
        $this->table(['Type', 'Requests', 'Tool calls', 'Unique IPs'], $typeRows);
        $this->line('  <fg=gray>assistant = genuine human use · generic = unlabelled clients (apps/harvesters) · bot = crawlers/monitors</>');

        $this->section('JSON-RPC methods');
        $this->table(['Method', 'Count'], $this->topRows($d['methods'], $limit));

        $this->section('Tools called');
        $this->table(['Tool', 'Calls'], $this->topRows($d['tools'], $limit));

        $label = $includeBots ? 'all clients' : 'excluding bots';
        $this->section("Top clients by tool calls ({$label})");
        $this->table(
            ['User agent', 'Type', 'Tool calls', 'Requests', 'IPs', 'Top tool'],
            $this->clientRows($d['clients'], $limit, $includeBots),
        );

        $this->section("Top source IPs by tool calls ({$label})");
        $this->table(
            ['IP', 'Tool calls', 'Client'],
            $this->ipRows($d['ips'], $limit, $includeBots),
        );

        $this->section('Assistant (human) tool calls per day');
        if ($d['assistantDaily'] === []) {
            $this->line('  <fg=gray>none in window</>');
        } else {
            $rows = [];
            foreach ($d['assistantDaily'] as $day => $n) {
                $rows[] = [$day, $this->bar($n), number_format($n)];
            }
            $this->table(['Date', '', 'Calls'], $rows);
        }

        $this->newLine();
    }

    private function section(string $title): void
    {
        $this->newLine();
        $this->line("<options=bold>{$title}</>");
    }

    /** @return array<string,bool> */
    private function allIps(array $clients): array
    {
        $ips = [];
        foreach ($clients as $c) {
            foreach (array_keys($c['ips'] ?? []) as $ip) {
                if ($ip !== '') {
                    $ips[$ip] = true;
                }
            }
        }

        return $ips;
    }

    /**
     * @param  array<string,int>  $counts
     * @return list<array{0:string,1:string}>
     */
    private function topRows(array $counts, int $limit): array
    {
        arsort($counts);
        $rows = [];
        foreach (array_slice($counts, 0, $limit, true) as $key => $n) {
            $rows[] = [$key, number_format($n)];
        }

        return $rows;
    }

    /** @return list<array<int,string>> */
    private function clientRows(array $clients, int $limit, bool $includeBots): array
    {
        $filtered = [];
        foreach ($clients as $ua => $c) {
            if (! $includeBots && ($c['type'] ?? 'generic') === 'bot') {
                continue;
            }
            $filtered[$ua] = $c;
        }
        uasort($filtered, fn ($a, $b) => ($b['tool_calls'] ?? 0) <=> ($a['tool_calls'] ?? 0)
            ?: ($b['requests'] ?? 0) <=> ($a['requests'] ?? 0));

        $rows = [];
        foreach (array_slice($filtered, 0, $limit, true) as $ua => $c) {
            $rows[] = [
                $this->short($ua, 44),
                $c['type'] ?? 'generic',
                number_format($c['tool_calls'] ?? 0),
                number_format($c['requests'] ?? 0),
                number_format(count($c['ips'] ?? [])),
                $this->topKey($c['tools'] ?? []),
            ];
        }

        return $rows;
    }

    /** @return list<array<int,string>> */
    private function ipRows(array $ips, int $limit, bool $includeBots): array
    {
        $filtered = [];
        foreach ($ips as $ip => $info) {
            if ($ip === '' || (! $includeBots && ($info['type'] ?? 'generic') === 'bot')) {
                continue;
            }
            $filtered[$ip] = $info;
        }
        uasort($filtered, fn ($a, $b) => ($b['tool_calls'] ?? 0) <=> ($a['tool_calls'] ?? 0));

        $rows = [];
        foreach (array_slice($filtered, 0, $limit, true) as $ip => $info) {
            $rows[] = [
                $ip,
                number_format($info['tool_calls'] ?? 0),
                $this->short($this->topKey($info['uas'] ?? [], asKeys: true), 40),
            ];
        }

        return $rows;
    }

    /**
     * Largest-count key of a map, or — when the map is a set of keys ($asKeys)
     * — the first/only key, used for the dominant UA behind an IP.
     *
     * @param  array<string,int|bool>  $map
     */
    private function topKey(array $map, bool $asKeys = false): string
    {
        if ($map === []) {
            return '—';
        }
        if ($asKeys) {
            $keys = array_keys($map);

            return count($keys) === 1 ? (string) $keys[0] : $keys[0].' (+'.(count($keys) - 1).')';
        }
        arsort($map);

        return (string) array_key_first($map);
    }

    private function short(string $s, int $max): string
    {
        $s = trim($s);

        return mb_strlen($s) > $max ? mb_substr($s, 0, $max - 1).'…' : $s;
    }

    private function bar(int $n): string
    {
        return str_repeat('▇', min(40, max(1, (int) ceil($n / 2))));
    }

    private function toJson(string $since, string $until, array $d): string
    {
        $typeSummary = [];
        foreach ($d['byType'] as $type => $t) {
            $typeSummary[$type] = [
                'requests' => $t['requests'],
                'tool_calls' => $t['tool_calls'],
                'unique_ips' => count($t['ips']),
            ];
        }

        $clients = [];
        foreach ($d['clients'] as $ua => $c) {
            $clients[] = [
                'ua' => $ua,
                'type' => $c['type'] ?? 'generic',
                'requests' => $c['requests'] ?? 0,
                'tool_calls' => $c['tool_calls'] ?? 0,
                'unique_ips' => count($c['ips'] ?? []),
                'top_tool' => $this->topKey($c['tools'] ?? []),
            ];
        }
        usort($clients, fn ($a, $b) => $b['tool_calls'] <=> $a['tool_calls'] ?: $b['requests'] <=> $a['requests']);

        arsort($d['methods']);
        arsort($d['tools']);

        return json_encode([
            'window' => ['since' => $since, 'until' => $until],
            'totals' => [
                'requests' => $d['requests'],
                'tool_calls' => $d['toolCalls'],
                'unique_ips' => count($this->allIps($d['clients'])),
                'errors' => $d['errors'],
                'avg_ms' => $d['msCount'] > 0 ? (int) round($d['msSum'] / $d['msCount']) : 0,
                'max_ms' => $d['msMax'],
            ],
            'by_type' => $typeSummary,
            'methods' => $d['methods'],
            'tools' => $d['tools'],
            'clients' => $clients,
            'assistant_daily' => $d['assistantDaily'],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    }
}
