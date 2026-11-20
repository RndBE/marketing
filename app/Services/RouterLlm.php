<?php

namespace App\Services;

use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;

/**
 * Klien router LLM kompatibel OpenAI, port dari copilot go-hidro
 * (go-hidro-golang/copilot.go: streamSekali, kirimStream; copilot_bantu.go: payloadLLM,
 * perbaikiPayload, gabungPanggilan). Konfigurasinya env yang sama: COPILOT_URL,
 * COPILOT_KUNCI, COPILOT_MODEL, COPILOT_MAKS_TOKEN, COPILOT_REASONING.
 *
 * Selalu streaming seperti go-hidro; token dikumpulkan lalu dikembalikan utuh.
 */
class RouterLlm
{
    /**
     * Satu putaran /chat/completions. Ditolak 400 sebelum ada jawaban = kirim ulang dengan
     * payload yang dibetulkan; gangguan sesaat = ulangi setelah jeda; maks 3 percobaan.
     *
     * @param  list<array<string, mixed>>  $pesan
     * @param  list<array<string, mixed>>  $alat
     * @param  (callable(string $jenis, string $isi): void)|null  $onDelta  dipanggil saat aliran datang:
     *                                                                      konten | nalar (potongan teks), alat (nama tool)
     * @return array{konten: string, nalar: string, alat: list<array<string, mixed>>, selesai: ?string, http: int, galat: string, gagal: bool}
     */
    public function chat(array $pesan, array $alat, bool $thinking, ?string $pilihAlat = null, ?callable $onDelta = null): array
    {
        $cfg = config('services.copilot');
        $payload = self::payload((string) $cfg['model'], $pesan, (int) $cfg['maks_token'], $alat, $thinking, (string) $cfg['reasoning']);

        if ($pilihAlat !== null && $alat !== []) {
            $payload['tool_choice'] = $pilihAlat;
        }

        $sudah = [];

        for ($coba = 1; $coba <= 3; $coba++) {
            $mulai = microtime(true);
            $h = $this->kirimStream($payload, $onDelta ?? static fn () => null);
            Log::info('copilot model', [
                'detik' => round(microtime(true) - $mulai, 1), 'thinking' => $thinking, 'alat' => count($h['alat']),
                'konten' => strlen($h['konten']), 'nalar' => strlen($h['nalar']), 'http' => $h['http'],
            ]);

            if (! $h['gagal']) {
                return $h;
            }

            if ($h['konten'] !== '' || in_array($h['http'], [401, 403], true)) {
                break;
            }

            if ($h['http'] === 400) {
                [$baru, $jenis] = self::perbaikiPayload($payload, $h['galat'], $sudah);

                if ($jenis === null) {
                    break;
                }

                Log::warning('copilot payload ditolak, kirim ulang', ['pesan' => $h['galat'], 'perbaikan' => $jenis]);
                $payload = $baru;
                $sudah[] = $jenis;

                continue;
            }

            // Gangguan sesaat (jaringan, 429, 5xx, galat di tengah aliran) sebelum token pertama.
            if ($coba < 3) {
                Log::warning('copilot model gagal, coba lagi', ['http' => $h['http'], 'pesan' => mb_substr($h['galat'], 0, 200)]);
                Sleep::for($coba * 3)->seconds();
            }
        }

        Log::error('copilot gagal', ['http' => $h['http'], 'pesan' => mb_substr($h['galat'], 0, 500), 'model' => $cfg['model']]);

        return $h;
    }

    /** DeepSeek memakai max_tokens + thinking, model lain max_completion_tokens. */
    public static function payload(string $model, array $pesan, int $maksToken, array $alat, bool $thinking, string $effort): array
    {
        $p = ['model' => $model, 'messages' => $pesan, 'stream' => true];

        if (str_contains(strtolower($model), 'deepseek')) {
            $p['max_tokens'] = $maksToken;
            $p['thinking'] = ['type' => $thinking ? 'enabled' : 'disabled'];

            if ($thinking) {
                $p['reasoning_effort'] = $effort;
            }
        } else {
            $p['max_completion_tokens'] = $maksToken;
        }

        if ($alat !== []) {
            $p['tools'] = $alat;
        }

        return $p;
    }

    /**
     * Alias combo di router bisa mendarat di provider berbeda: tukar nama field batas
     * token, atau buang tool_choice / param penalaran yang ditolak (400).
     *
     * @return array{0: ?array, 1: ?string} payload baru dan jenis perbaikan; [null, null] = tidak bisa diperbaiki
     */
    public static function perbaikiPayload(array $p, string $pesanGalat, array $sudah): array
    {
        $pesan = strtolower($pesanGalat);

        if ($pesan === '') {
            return [null, null];
        }

        if (! in_array('token_field', $sudah, true)) {
            foreach (['max_tokens' => 'max_completion_tokens', 'max_completion_tokens' => 'max_tokens'] as $lama => $baru) {
                if (array_key_exists($lama, $p) && str_contains($pesan, $baru)) {
                    $p[$baru] = $p[$lama];
                    unset($p[$lama]);

                    return [$p, 'token_field'];
                }
            }
        }

        if (isset($p['tool_choice']) && ! in_array('tool_choice', $sudah, true) && str_contains($pesan, 'tool_choice')) {
            unset($p['tool_choice'], $p['tools']);

            return [$p, 'tool_choice'];
        }

        if (! in_array('penalaran', $sudah, true) && (isset($p['thinking']) || isset($p['reasoning_effort']))
            && (str_contains($pesan, 'thinking') || str_contains($pesan, 'reasoning_effort'))) {
            unset($p['thinking'], $p['reasoning_effort']);

            return [$p, 'penalaran'];
        }

        return [null, null];
    }

    /** Satu permintaan streaming; jawaban, reasoning, dan tool_calls (datang dicicil per chunk) dikumpulkan. */
    private function kirimStream(array $payload, callable $onDelta): array
    {
        $h = ['konten' => '', 'nalar' => '', 'alat' => [], 'selesai' => null, 'http' => 0, 'galat' => '', 'gagal' => true];
        $cfg = config('services.copilot');

        try {
            $res = Http::withToken((string) $cfg['kunci'])
                ->accept('text/event-stream')
                ->connectTimeout(10)
                ->timeout(180)
                ->withOptions(['stream' => true])
                ->post(rtrim((string) $cfg['url'], '/').'/chat/completions', $payload);
        } catch (ConnectionException $e) {
            $h['galat'] = $e->getMessage();

            return $h;
        }

        $h['http'] = $res->status();

        if ($h['http'] !== 200) {
            $badan = $res->body();
            $galat = json_decode($badan, true)['error'] ?? null;
            $h['galat'] = is_array($galat) ? ($galat['message'] ?? json_encode($galat)) : ((string) $galat ?: ($badan ?: "HTTP {$h['http']}"));
            Log::error('copilot API', ['http' => $h['http'], 'pesan' => mb_substr($h['galat'], 0, 500)]);

            return $h;
        }

        $alat = [];

        try {
            $aliran = $res->toPsrResponse()->getBody();

            while (! $aliran->eof()) {
                $baris = trim(Utils::readLine($aliran));

                if (! str_starts_with($baris, 'data:') || $baris === 'data: [DONE]') {
                    continue;
                }

                $d = json_decode(ltrim(substr($baris, 5)), true);

                if (! is_array($d)) {
                    continue;
                }

                if (! empty($d['error'])) {
                    $h['galat'] = $d['error']['message'] ?? json_encode($d['error']);

                    continue;
                }

                $pilihan = $d['choices'][0] ?? null;

                if (! is_array($pilihan)) {
                    continue;
                }

                $h['selesai'] = $pilihan['finish_reason'] ?? $h['selesai'];
                $delta = $pilihan['delta'] ?? [];

                foreach (['nalar' => 'reasoning_content', 'konten' => 'content'] as $kunci => $field) {
                    $potong = (string) ($delta[$field] ?? '');

                    if ($potong !== '') {
                        $h[$kunci] .= $potong;
                        $onDelta($kunci, $potong);
                    }
                }

                foreach ($delta['tool_calls'] ?? [] as $tc) {
                    $i = (int) ($tc['index'] ?? 0);
                    $alat[$i] ??= ['id' => '', 'type' => 'function', 'function' => ['name' => '', 'arguments' => '']];
                    $alat[$i]['id'] .= $tc['id'] ?? '';
                    $alat[$i]['function']['name'] .= $tc['function']['name'] ?? '';
                    $alat[$i]['function']['arguments'] .= $tc['function']['arguments'] ?? '';

                    if (($tc['function']['name'] ?? '') !== '') {
                        $onDelta('alat', $alat[$i]['function']['name']);
                    }
                }
            }
        } catch (\RuntimeException $e) {
            Log::error('copilot stream baca', ['err' => $e->getMessage()]);
            $h['galat'] = $e->getMessage();
        }

        ksort($alat);
        $h['alat'] = array_values($alat);
        $h['gagal'] = $h['galat'] !== '';

        return $h;
    }
}
