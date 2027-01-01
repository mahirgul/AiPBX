<?php
/**
 * Model-specific provisioning profiles for Fanvil SIP phones:
 *  - format:    'sysconf' (<sysConf> XML for XU/X-V2/X30x/X210/X7/X1S/V-series/H2U/W-series)
 *               or 'legacy' (<VOIP_CONFIG_FILE> XML for pre-2019 X3S/X4/X5S/X6/H3/H5).
 *  - tls_code:  SIP <Transport> value for TLS ('3' on modern <sysConf>, '2' on legacy firmware).
 *  - need_reg:  true on W-series Wi-Fi handsets that also check <NeedRegOn>.
 *  - xml_file:  true on W-series models that may request <mac>.xml in addition to <mac>.cfg.
 *  - video:     true on video-capable desk phones (adds H264 VideoCodecMap/VideoCodecSets).
 *  - dss_mode:  how programmable keys are arranged inside <dsskey>:
 *                 'none'     — no programmable keys (X301 series)
 *                 'side'     — single <dssSide index="1"> list (X3U, X303, W6xxW)
 *                 'internal' — paginated <internal index="1..P"> blocks (V61–V67, X1S, X7, X7A, H2U)
 *                 'split'    — top line keys 1..top in <dssSide index="1">, remaining keys paginated
 *                              into <internal index="1..P"> (X4U, X5U, X6U, X7C, X210, X210i)
 *                 'legacy'   — flat <Function_Key_Entry><ID>FkeyN</ID> inside <PHONE_CONFIG_MODULE>
 *  - top:       number of keys placed in <dssSide index="1"> when dss_mode === 'split'.
 *  - per_page:  keys per <internal index="P"> page when dss_mode is 'internal' or 'split'.
 */
final class FanvilLayout
{
    /** AiPBX codec key => Fanvil AudioCodecSets / VoiceCodecMap token. */
    private const CODEC_MAP = [
        'opus' => 'OPUS',
        'g722' => 'G722',
        'pcma' => 'PCMA',
        'pcmu' => 'PCMU',
        'g729' => 'G729',
    ];

    /** AiPBX UI language code => Fanvil <DefaultLanguage> / <Language> code. */
    private const LANGUAGES = [
        'en' => 'en',
        'tr' => 'tr',
        'de' => 'de',
        'fr' => 'fr',
        'es' => 'es',
        'it' => 'it',
        'pt' => 'pt',
        'ru' => 'ru',
        'pl' => 'pl',
        'nl' => 'nl',
        'cs' => 'cz',
        'uk' => 'ua',
        'hr' => 'hr',
        'zh' => 'cn',
    ];

    /** @var array<string, array{format: string, tls_code: string, need_reg: bool, xml_file: bool, video: bool, dss_mode: string, top: int, per_page: int}> */
    private const PROFILES = [
        // V-series (Prime Business & Flagship)
        'fanvil-v61g'   => ['format' => 'sysconf', 'tls_code' => '3', 'need_reg' => false, 'xml_file' => false, 'video' => false, 'dss_mode' => 'internal', 'top' => 0, 'per_page' => 4],
        'fanvil-v61w'   => ['format' => 'sysconf', 'tls_code' => '3', 'need_reg' => false, 'xml_file' => false, 'video' => false, 'dss_mode' => 'internal', 'top' => 0, 'per_page' => 4],
        'fanvil-v62'    => ['format' => 'sysconf', 'tls_code' => '3', 'need_reg' => false, 'xml_file' => false, 'video' => false, 'dss_mode' => 'internal', 'top' => 0, 'per_page' => 5],
        'fanvil-v62g'   => ['format' => 'sysconf', 'tls_code' => '3', 'need_reg' => false, 'xml_file' => false, 'video' => false, 'dss_mode' => 'internal', 'top' => 0, 'per_page' => 7],
        'fanvil-v62w'   => ['format' => 'sysconf', 'tls_code' => '3', 'need_reg' => false, 'xml_file' => false, 'video' => false, 'dss_mode' => 'internal', 'top' => 0, 'per_page' => 7],
        'fanvil-v62pro' => ['format' => 'sysconf', 'tls_code' => '3', 'need_reg' => false, 'xml_file' => false, 'video' => false, 'dss_mode' => 'internal', 'top' => 0, 'per_page' => 7],
        'fanvil-v63'    => ['format' => 'sysconf', 'tls_code' => '3', 'need_reg' => false, 'xml_file' => false, 'video' => false, 'dss_mode' => 'internal', 'top' => 0, 'per_page' => 7],
        'fanvil-v64'    => ['format' => 'sysconf', 'tls_code' => '3', 'need_reg' => false, 'xml_file' => false, 'video' => false, 'dss_mode' => 'internal', 'top' => 0, 'per_page' => 7],
        'fanvil-v65'    => ['format' => 'sysconf', 'tls_code' => '3', 'need_reg' => false, 'xml_file' => false, 'video' => false, 'dss_mode' => 'internal', 'top' => 0, 'per_page' => 9],
        'fanvil-v66'    => ['format' => 'sysconf', 'tls_code' => '3', 'need_reg' => false, 'xml_file' => false, 'video' => true,  'dss_mode' => 'internal', 'top' => 0, 'per_page' => 29],
        'fanvil-v66pro' => ['format' => 'sysconf', 'tls_code' => '3', 'need_reg' => false, 'xml_file' => false, 'video' => true,  'dss_mode' => 'internal', 'top' => 0, 'per_page' => 29],
        'fanvil-v67'    => ['format' => 'sysconf', 'tls_code' => '3', 'need_reg' => false, 'xml_file' => false, 'video' => true,  'dss_mode' => 'internal', 'top' => 0, 'per_page' => 29],

        // X30x series (Entry & Enterprise)
        'fanvil-x301'   => ['format' => 'sysconf', 'tls_code' => '3', 'need_reg' => false, 'xml_file' => false, 'video' => false, 'dss_mode' => 'none', 'top' => 0, 'per_page' => 0],
        'fanvil-x301p'  => ['format' => 'sysconf', 'tls_code' => '3', 'need_reg' => false, 'xml_file' => false, 'video' => false, 'dss_mode' => 'none', 'top' => 0, 'per_page' => 0],
        'fanvil-x301g'  => ['format' => 'sysconf', 'tls_code' => '3', 'need_reg' => false, 'xml_file' => false, 'video' => false, 'dss_mode' => 'none', 'top' => 0, 'per_page' => 0],
        'fanvil-x301w'  => ['format' => 'sysconf', 'tls_code' => '3', 'need_reg' => false, 'xml_file' => false, 'video' => false, 'dss_mode' => 'none', 'top' => 0, 'per_page' => 0],
        'fanvil-x303'   => ['format' => 'sysconf', 'tls_code' => '3', 'need_reg' => false, 'xml_file' => false, 'video' => false, 'dss_mode' => 'side', 'top' => 0, 'per_page' => 0],
        'fanvil-x303p'  => ['format' => 'sysconf', 'tls_code' => '3', 'need_reg' => false, 'xml_file' => false, 'video' => false, 'dss_mode' => 'side', 'top' => 0, 'per_page' => 0],
        'fanvil-x303g'  => ['format' => 'sysconf', 'tls_code' => '3', 'need_reg' => false, 'xml_file' => false, 'video' => false, 'dss_mode' => 'side', 'top' => 0, 'per_page' => 0],
        'fanvil-x303w'  => ['format' => 'sysconf', 'tls_code' => '3', 'need_reg' => false, 'xml_file' => false, 'video' => false, 'dss_mode' => 'side', 'top' => 0, 'per_page' => 0],

        // XU / XU-V2 / X1S / X7 / X210 series (modern <sysConf>)
        'fanvil-x1s'    => ['format' => 'sysconf', 'tls_code' => '3', 'need_reg' => false, 'xml_file' => false, 'video' => false, 'dss_mode' => 'internal', 'top' => 0,  'per_page' => 2],
        'fanvil-x1sp'   => ['format' => 'sysconf', 'tls_code' => '3', 'need_reg' => false, 'xml_file' => false, 'video' => false, 'dss_mode' => 'internal', 'top' => 0,  'per_page' => 2],
        'fanvil-x1sg'   => ['format' => 'sysconf', 'tls_code' => '3', 'need_reg' => false, 'xml_file' => false, 'video' => false, 'dss_mode' => 'internal', 'top' => 0,  'per_page' => 2],
        'fanvil-x3u'    => ['format' => 'sysconf', 'tls_code' => '3', 'need_reg' => false, 'xml_file' => false, 'video' => false, 'dss_mode' => 'side',     'top' => 0,  'per_page' => 0],
        'fanvil-x3upro' => ['format' => 'sysconf', 'tls_code' => '3', 'need_reg' => false, 'xml_file' => false, 'video' => false, 'dss_mode' => 'side',     'top' => 0,  'per_page' => 0],
        'fanvil-x4u'    => ['format' => 'sysconf', 'tls_code' => '3', 'need_reg' => false, 'xml_file' => false, 'video' => false, 'dss_mode' => 'split',    'top' => 3,  'per_page' => 6],
        'fanvil-x4uv2'  => ['format' => 'sysconf', 'tls_code' => '3', 'need_reg' => false, 'xml_file' => false, 'video' => false, 'dss_mode' => 'split',    'top' => 3,  'per_page' => 6],
        'fanvil-x5u'    => ['format' => 'sysconf', 'tls_code' => '3', 'need_reg' => false, 'xml_file' => false, 'video' => false, 'dss_mode' => 'split',    'top' => 4,  'per_page' => 6],
        'fanvil-x5uv2'  => ['format' => 'sysconf', 'tls_code' => '3', 'need_reg' => false, 'xml_file' => false, 'video' => false, 'dss_mode' => 'split',    'top' => 4,  'per_page' => 6],
        'fanvil-x6u'    => ['format' => 'sysconf', 'tls_code' => '3', 'need_reg' => false, 'xml_file' => false, 'video' => false, 'dss_mode' => 'split',    'top' => 5,  'per_page' => 12],
        'fanvil-x6uv2'  => ['format' => 'sysconf', 'tls_code' => '3', 'need_reg' => false, 'xml_file' => false, 'video' => false, 'dss_mode' => 'split',    'top' => 5,  'per_page' => 12],
        'fanvil-x7'     => ['format' => 'sysconf', 'tls_code' => '3', 'need_reg' => false, 'xml_file' => false, 'video' => true,  'dss_mode' => 'internal', 'top' => 0,  'per_page' => 32],
        'fanvil-x7c'    => ['format' => 'sysconf', 'tls_code' => '3', 'need_reg' => false, 'xml_file' => false, 'video' => true,  'dss_mode' => 'split',    'top' => 12, 'per_page' => 12],
        'fanvil-x7a'    => ['format' => 'sysconf', 'tls_code' => '3', 'need_reg' => false, 'xml_file' => false, 'video' => true,  'dss_mode' => 'internal', 'top' => 0,  'per_page' => 28],
        'fanvil-x210'   => ['format' => 'sysconf', 'tls_code' => '3', 'need_reg' => false, 'xml_file' => false, 'video' => true,  'dss_mode' => 'split',    'top' => 10, 'per_page' => 32],
        'fanvil-x210i'  => ['format' => 'sysconf', 'tls_code' => '3', 'need_reg' => false, 'xml_file' => false, 'video' => true,  'dss_mode' => 'split',    'top' => 10, 'per_page' => 32],

        // Classic X series (pre-2019 <VOIP_CONFIG_FILE> XML)
        'fanvil-x3s'    => ['format' => 'legacy', 'tls_code' => '2', 'need_reg' => false, 'xml_file' => false, 'video' => false, 'dss_mode' => 'legacy', 'top' => 0, 'per_page' => 0],
        'fanvil-x3sp'   => ['format' => 'legacy', 'tls_code' => '2', 'need_reg' => false, 'xml_file' => false, 'video' => false, 'dss_mode' => 'legacy', 'top' => 0, 'per_page' => 0],
        'fanvil-x3sg'   => ['format' => 'legacy', 'tls_code' => '2', 'need_reg' => false, 'xml_file' => false, 'video' => false, 'dss_mode' => 'legacy', 'top' => 0, 'per_page' => 0],
        'fanvil-x3g'    => ['format' => 'legacy', 'tls_code' => '2', 'need_reg' => false, 'xml_file' => false, 'video' => false, 'dss_mode' => 'legacy', 'top' => 0, 'per_page' => 0],
        'fanvil-x4'     => ['format' => 'legacy', 'tls_code' => '2', 'need_reg' => false, 'xml_file' => false, 'video' => false, 'dss_mode' => 'legacy', 'top' => 0, 'per_page' => 0],
        'fanvil-x4g'    => ['format' => 'legacy', 'tls_code' => '2', 'need_reg' => false, 'xml_file' => false, 'video' => false, 'dss_mode' => 'legacy', 'top' => 0, 'per_page' => 0],
        'fanvil-x5s'    => ['format' => 'legacy', 'tls_code' => '2', 'need_reg' => false, 'xml_file' => false, 'video' => false, 'dss_mode' => 'legacy', 'top' => 0, 'per_page' => 0],
        'fanvil-x6'     => ['format' => 'legacy', 'tls_code' => '2', 'need_reg' => false, 'xml_file' => false, 'video' => false, 'dss_mode' => 'legacy', 'top' => 0, 'per_page' => 0],

        // H-series (Hotel)
        'fanvil-h2u'    => ['format' => 'sysconf', 'tls_code' => '3', 'need_reg' => false, 'xml_file' => false, 'video' => false, 'dss_mode' => 'internal', 'top' => 0, 'per_page' => 10],
        'fanvil-h2uv2'  => ['format' => 'sysconf', 'tls_code' => '3', 'need_reg' => false, 'xml_file' => false, 'video' => false, 'dss_mode' => 'internal', 'top' => 0, 'per_page' => 10],
        'fanvil-h3'     => ['format' => 'legacy',  'tls_code' => '2', 'need_reg' => false, 'xml_file' => false, 'video' => false, 'dss_mode' => 'legacy',   'top' => 0, 'per_page' => 0],
        'fanvil-h3w'    => ['format' => 'legacy',  'tls_code' => '2', 'need_reg' => false, 'xml_file' => false, 'video' => false, 'dss_mode' => 'legacy',   'top' => 0, 'per_page' => 0],
        'fanvil-h5'     => ['format' => 'legacy',  'tls_code' => '2', 'need_reg' => false, 'xml_file' => false, 'video' => false, 'dss_mode' => 'legacy',   'top' => 0, 'per_page' => 0],
        'fanvil-h5w'    => ['format' => 'legacy',  'tls_code' => '2', 'need_reg' => false, 'xml_file' => false, 'video' => false, 'dss_mode' => 'legacy',   'top' => 0, 'per_page' => 0],

        // W-series (LINKVIL Wi-Fi handsets)
        'fanvil-w610w'  => ['format' => 'sysconf', 'tls_code' => '3', 'need_reg' => true, 'xml_file' => true, 'video' => false, 'dss_mode' => 'side', 'top' => 0, 'per_page' => 0],
        'fanvil-w611w'  => ['format' => 'sysconf', 'tls_code' => '3', 'need_reg' => true, 'xml_file' => true, 'video' => false, 'dss_mode' => 'side', 'top' => 0, 'per_page' => 0],
        'fanvil-w620w'  => ['format' => 'sysconf', 'tls_code' => '3', 'need_reg' => true, 'xml_file' => true, 'video' => false, 'dss_mode' => 'side', 'top' => 0, 'per_page' => 0],
    ];

    /** @return array{format: string, tls_code: string, need_reg: bool, xml_file: bool, video: bool, dss_mode: string, top: int, per_page: int} */
    public static function profile(string $model): array
    {
        return self::PROFILES[$model] ?? [
            'format' => 'sysconf',
            'tls_code' => '3',
            'need_reg' => false,
            'xml_file' => false,
            'video' => false,
            'dss_mode' => 'internal',
            'top' => 0,
            'per_page' => 6,
        ];
    }

    public static function isLegacy(string $model): bool
    {
        return self::profile($model)['format'] === 'legacy';
    }

    public static function transportCode(string $model, string $transport): string
    {
        return match ($transport) {
            'tcp' => '1',
            'tls' => self::profile($model)['tls_code'],
            default => '0',
        };
    }

    public static function language(string $lang): string
    {
        return self::LANGUAGES[strtolower(trim($lang))] ?? 'en';
    }

    /**
     * Ordered Fanvil codec list string (e.g. "G722,PCMA,PCMU").
     *
     * @param list<string> $codecs
     */
    public static function codecList(array $codecs): string
    {
        $out = [];
        foreach ($codecs as $c) {
            $k = strtolower(trim($c));
            if (isset(self::CODEC_MAP[$k]) && !in_array(self::CODEC_MAP[$k], $out, true)) {
                $out[] = self::CODEC_MAP[$k];
            }
        }
        return $out !== [] ? implode(',', $out) : 'G722,PCMA,PCMU';
    }
}
