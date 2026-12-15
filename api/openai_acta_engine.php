<?php
/**
 * Motor avanzado de generacion, auditoria y evaluacion de Actas Institucionales.
 * Soporta arquitectura multiagente (Analista -> Redactor -> Auditor),
 * tres modos (rapido, profesional, exhaustivo), Structured Outputs,
 * segmentacion con solapamiento para reuniones extensas y regeneracion por seccion.
 */

require_once __DIR__ . '/acta_context_config.php';

function loadActaPrompt(string $name): string {
    $safeName = preg_replace('/[^a-zA-Z0-9_\-]/', '', $name);
    $path = __DIR__ . '/prompts/' . $safeName . '.txt';
    if (!is_file($path)) {
        throw new RuntimeException("Prompt no encontrado: {$safeName}");
    }
    return trim((string)file_get_contents($path));
}

function getActaEngineConfig(): array {
    $defaultModel = trim((string)(getenv('OPENAI_ACTA_MODEL') ?: 'gpt-4.1-mini'));
    $analystModel = trim((string)(getenv('OPENAI_ACTA_MODEL_ANALYST') ?: $defaultModel));
    $writerModel  = trim((string)(getenv('OPENAI_ACTA_MODEL_WRITER') ?: $defaultModel));
    $auditorModel = trim((string)(getenv('OPENAI_ACTA_MODEL_AUDITOR') ?: $defaultModel));
    $evalModel    = trim((string)(getenv('OPENAI_ACTA_MODEL_EVALUATOR') ?: $defaultModel));

    $maxOut = (int)(getenv('OPENAI_ACTA_MAX_OUTPUT_TOKENS') ?: 12000);
    if ($maxOut < 1024) $maxOut = 1024;
    if ($maxOut > 32000) $maxOut = 32000;

    $threshold = (float)(getenv('ACTA_QUALITY_THRESHOLD') ?: 90);
    if ($threshold < 50) $threshold = 50;
    if ($threshold > 100) $threshold = 100;

    $maxCorr = (int)(getenv('ACTA_MAX_CORRECTION_ATTEMPTS') ?: 1);
    if ($maxCorr < 0) $maxCorr = 0;
    if ($maxCorr > 2) $maxCorr = 2;

    $reasoningEffort = strtolower(trim((string)(getenv('OPENAI_ACTA_REASONING_EFFORT') ?: '')));
    if (!in_array($reasoningEffort, ['low', 'medium', 'high'], true)) {
        $reasoningEffort = '';
    }

    $tempRaw = getenv('OPENAI_ACTA_TEMPERATURE');
    $temperature = ($tempRaw !== false && $tempRaw !== '') ? (float)$tempRaw : 0.15;
    $temperature = max(0.0, min(1.0, $temperature));

    return [
        'api_key' => trim((string)getenv('OPENAI_API_KEY')),
        'model_default' => $defaultModel,
        'model_analyst' => $analystModel,
        'model_writer' => $writerModel,
        'model_auditor' => $auditorModel,
        'model_evaluator' => $evalModel,
        'max_output_tokens' => $maxOut,
        'quality_threshold' => $threshold,
        'max_correction_attempts' => $maxCorr,
        'reasoning_effort' => $reasoningEffort,
        'temperature' => $temperature,
    ];
}

function isReasoningModel(string $model): bool {
    return (bool)preg_match('/^(o1|o3|o4|gpt-5)/i', trim($model));
}

function getModelContextWindow(string $model): int {
    $m = strtolower(trim($model));
    if (strpos($m, 'gpt-4.1') === 0 || strpos($m, 'gpt-5') === 0) {
        return 1000000;
    }
    if (strpos($m, 'gpt-4o') === 0 || preg_match('/^(o1|o3|o4)/', $m)) {
        return 128000;
    }
    return 16384;
}

function safeStrlen(string $text): int {
    return function_exists('mb_strlen') ? mb_strlen($text, 'UTF-8') : strlen($text);
}

function safeSubstr(string $text, int $start, ?int $length = null): string {
    if (function_exists('mb_substr')) {
        return mb_substr($text, $start, $length, 'UTF-8');
    }
    return $length === null ? substr($text, $start) : substr($text, $start, $length);
}

function safeStrrpos(string $haystack, string $needle): int|false {
    if (function_exists('mb_strrpos')) {
        return mb_strrpos($haystack, $needle, 0, 'UTF-8');
    }
    return strrpos($haystack, $needle);
}

function estimateTokens(string $text): int {
    $len = safeStrlen($text);
    return (int)ceil($len / 3.5);
}

function sanitizeUntrustedTranscript(string $transcript): string {
    $clean = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $transcript);
    return trim((string)$clean);
}

function wrapUntrustedTranscript(string $transcript): string {
    $clean = sanitizeUntrustedTranscript($transcript);
    return "<<<TRANSCRIPCION_INICIO>>>\n" . $clean . "\n<<<TRANSCRIPCION_FIN>>>";
}

function segmentTranscriptWithOverlap(string $transcript, int $maxTokensPerChunk = 12000, int $overlapTokens = 500): array {
    $clean = sanitizeUntrustedTranscript($transcript);
    if ($clean === '') {
        return [];
    }

    if (estimateTokens($clean) <= $maxTokensPerChunk) {
        return [$clean];
    }

    $maxChars = max(4000, (int)floor($maxTokensPerChunk * 3.5));
    $overlapChars = max(200, min((int)floor($maxChars * 0.2), (int)floor($overlapTokens * 3.5)));

    $chunks = [];
    $totalLen = safeStrlen($clean);
    $offset = 0;

    while ($offset < $totalLen) {
        $sliceLen = min($maxChars, $totalLen - $offset);
        $segment = safeSubstr($clean, $offset, $sliceLen);

        if ($offset + $sliceLen < $totalLen) {
            // Buscar un salto de linea o fin de oracion en el ultimo 20% del segmento
            $searchStart = (int)floor($sliceLen * 0.8);
            $tail = safeSubstr($segment, $searchStart);
            $breakPos = safeStrrpos($tail, "\n");
            if ($breakPos === false) {
                $breakPos = safeStrrpos($tail, '. ');
                if ($breakPos !== false) {
                    $breakPos += 1;
                }
            }
            if ($breakPos !== false && $breakPos > 0) {
                $sliceLen = $searchStart + $breakPos + 1;
                $segment = safeSubstr($clean, $offset, $sliceLen);
            }
        }

        $trimmed = trim($segment);
        if ($trimmed !== '') {
            $chunks[] = $trimmed;
        }

        if ($offset + $sliceLen >= $totalLen) {
            break;
        }
        $nextOffset = $offset + $sliceLen - $overlapChars;
        $offset = ($nextOffset > $offset) ? $nextOffset : ($offset + $sliceLen);
    }

    return $chunks;
}

function getAnalistaJsonSchema(): array {
    return [
        'name' => 'analisis_reunion',
        'strict' => true,
        'schema' => [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => [
                'proposito_principal',
                'ejes_tematicos',
                'hechos_verificables',
                'datos_tecnicos',
                'decisiones_adoptadas',
                'propuestas_no_aprobadas',
                'compromisos_explicitos',
                'actividades_realizadas',
                'actividades_pendientes',
                'datos_inciertos',
                'hallazgos_clasificados',
            ],
            'properties' => [
                'proposito_principal' => ['type' => 'string'],
                'ejes_tematicos' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['tema', 'detalle', 'referencia_temporal'],
                        'properties' => [
                            'tema' => ['type' => 'string'],
                            'detalle' => ['type' => 'string'],
                            'referencia_temporal' => ['type' => 'string'],
                        ],
                    ],
                ],
                'hechos_verificables' => ['type' => 'array', 'items' => ['type' => 'string']],
                'datos_tecnicos' => ['type' => 'array', 'items' => ['type' => 'string']],
                'decisiones_adoptadas' => ['type' => 'array', 'items' => ['type' => 'string']],
                'propuestas_no_aprobadas' => ['type' => 'array', 'items' => ['type' => 'string']],
                'compromisos_explicitos' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['actividad', 'responsable', 'fecha_cumplimiento'],
                        'properties' => [
                            'actividad' => ['type' => 'string'],
                            'responsable' => ['type' => 'string'],
                            'fecha_cumplimiento' => ['type' => 'string'],
                        ],
                    ],
                ],
                'actividades_realizadas' => ['type' => 'array', 'items' => ['type' => 'string']],
                'actividades_pendientes' => ['type' => 'array', 'items' => ['type' => 'string']],
                'datos_inciertos' => ['type' => 'array', 'items' => ['type' => 'string']],
                'hallazgos_clasificados' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['categoria', 'hallazgo', 'respaldo_fragmento'],
                        'properties' => [
                            'categoria' => [
                                'type' => 'string',
                                'enum' => [
                                    'Hecho reportado',
                                    'Actividad ejecutada',
                                    'Actividad programada',
                                    'Problema identificado',
                                    'Observación',
                                    'Recomendación',
                                    'Propuesta',
                                    'Decisión',
                                    'Acuerdo',
                                    'Compromiso explícito',
                                    'Actividad pendiente',
                                    'Información incierta',
                                ],
                            ],
                            'hallazgo' => ['type' => 'string'],
                            'respaldo_fragmento' => ['type' => 'string'],
                        ],
                    ],
                ],
            ],
        ],
    ];
}

function getActaJsonSchema(): array {
    return [
        'name' => 'acta_institucional',
        'strict' => true,
        'schema' => [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => [
                'titulo_reunion',
                'objeto',
                'resumen',
                'desarrollo',
                'conclusiones',
                'compromisos',
                'observaciones_validacion',
            ],
            'properties' => [
                'titulo_reunion' => ['type' => 'string'],
                'objeto' => ['type' => 'string'],
                'resumen' => ['type' => 'string'],
                'desarrollo' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['titulo', 'contenido'],
                        'properties' => [
                            'titulo' => ['type' => 'string'],
                            'contenido' => ['type' => 'string'],
                        ],
                    ],
                ],
                'conclusiones' => ['type' => 'array', 'items' => ['type' => 'string']],
                'compromisos' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['actividad', 'responsable', 'fecha_cumplimiento'],
                        'properties' => [
                            'actividad' => ['type' => 'string'],
                            'responsable' => ['type' => 'string'],
                            'fecha_cumplimiento' => ['type' => 'string'],
                        ],
                    ],
                ],
                'observaciones_validacion' => ['type' => 'array', 'items' => ['type' => 'string']],
            ],
        ],
    ];
}

function getEvaluacionJsonSchema(): array {
    return [
        'name' => 'evaluacion_calidad_acta',
        'strict' => true,
        'schema' => [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => [
                'fidelidad_transcripcion',
                'cobertura_temas',
                'profundidad_desarrollo',
                'calidad_redaccion',
                'pertinencia_conclusiones',
                'precision_compromisos',
                'cobertura_proposito_integral',
                'adecuacion_abstraccion_objeto',
                'fidelidad_semantica',
                'conservacion_info_sustancial',
                'redundancia_entre_secciones',
                'afirmaciones_sin_respaldo',
                'compromisos_incorrectos',
                'info_omitida_entre_etapas',
                'errores_criticos',
                'observaciones_mejora',
            ],
            'properties' => [
                'fidelidad_transcripcion' => ['type' => 'number'],
                'cobertura_temas' => ['type' => 'number'],
                'profundidad_desarrollo' => ['type' => 'number'],
                'calidad_redaccion' => ['type' => 'number'],
                'pertinencia_conclusiones' => ['type' => 'number'],
                'precision_compromisos' => ['type' => 'number'],
                'cobertura_proposito_integral' => ['type' => 'number'],
                'adecuacion_abstraccion_objeto' => ['type' => 'number'],
                'fidelidad_semantica' => ['type' => 'number'],
                'conservacion_info_sustancial' => ['type' => 'number'],
                'redundancia_entre_secciones' => ['type' => 'number'],
                'afirmaciones_sin_respaldo' => ['type' => 'integer'],
                'compromisos_incorrectos' => ['type' => 'integer'],
                'info_omitida_entre_etapas' => ['type' => 'integer'],
                'errores_criticos' => ['type' => 'array', 'items' => ['type' => 'string']],
                'observaciones_mejora' => ['type' => 'string'],
            ],
        ],
    ];
}

function getSeccionJsonSchema(string $seccion): array {
    switch ($seccion) {
        case 'objeto':
            $prop = ['objeto' => ['type' => 'string']];
            $req = ['objeto'];
            break;
        case 'resumen':
            $prop = ['resumen' => ['type' => 'string']];
            $req = ['resumen'];
            break;
        case 'desarrollo':
            $prop = [
                'desarrollo' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['titulo', 'contenido'],
                        'properties' => [
                            'titulo' => ['type' => 'string'],
                            'contenido' => ['type' => 'string'],
                        ],
                    ],
                ],
            ];
            $req = ['desarrollo'];
            break;
        case 'conclusiones':
            $prop = ['conclusiones' => ['type' => 'array', 'items' => ['type' => 'string']]];
            $req = ['conclusiones'];
            break;
        case 'compromisos':
            $prop = [
                'compromisos' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['actividad', 'responsable', 'fecha_cumplimiento'],
                        'properties' => [
                            'actividad' => ['type' => 'string'],
                            'responsable' => ['type' => 'string'],
                            'fecha_cumplimiento' => ['type' => 'string'],
                        ],
                    ],
                ],
            ];
            $req = ['compromisos'];
            break;
        default:
            throw new InvalidArgumentException("Seccion no soportada: {$seccion}");
    }

    return [
        'name' => 'regenerar_' . $seccion,
        'strict' => true,
        'schema' => [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => $req,
            'properties' => $prop,
        ],
    ];
}

function defaultHttpTransport(string $url, array $headers, array $payload, int $timeout = 120): array {
    $ch = curl_init($url);
    $isLocal = in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true);
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_CONNECTTIMEOUT => 15,
    ];
    if ($isLocal && empty(ini_get('curl.cainfo'))) {
        $opts[CURLOPT_SSL_VERIFYPEER] = false;
    }
    curl_setopt_array($ch, $opts);
    $body = curl_exec($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr = curl_error($ch);
    curl_close($ch);

    return [
        'status' => $httpCode,
        'body' => $body !== false ? (string)$body : '',
        'error' => $curlErr,
    ];
}

function callOpenAIStructured(
    string $apiKey,
    string $model,
    string $systemPrompt,
    string $userPrompt,
    array $jsonSchema,
    array $config,
    ?callable $transport = null
): array {
    if ($apiKey === '' && $transport === null) {
        throw new RuntimeException('OPENAI_API_KEY no configurada en las variables de entorno.');
    }

    $http = $transport ?? 'defaultHttpTransport';
    $url = 'https://api.openai.com/v1/chat/completions';
    $headers = [
        'Content-Type: application/json',
        'Authorization: Bearer ' . $apiKey,
    ];

    $maxTokens = (int)($config['max_output_tokens'] ?? 12000);
    $maxAttempts = 3;
    $lastError = 'Error desconocido al consultar OpenAI.';

    for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
        $payload = [
            'model' => $model,
            'messages' => [
                ['role' => 'system', 'content' => $systemPrompt],
                ['role' => 'user', 'content' => $userPrompt],
            ],
            'response_format' => [
                'type' => 'json_schema',
                'json_schema' => $jsonSchema,
            ],
        ];

        if (isReasoningModel($model)) {
            $payload['max_completion_tokens'] = $maxTokens;
            if (!empty($config['reasoning_effort'])) {
                $payload['reasoning_effort'] = $config['reasoning_effort'];
            }
        } else {
            $payload['max_tokens'] = $maxTokens;
            $payload['temperature'] = $config['temperature'] ?? 0.15;
        }

        $res = $http($url, $headers, $payload, 120);
        $status = (int)($res['status'] ?? 0);
        $body = (string)($res['body'] ?? '');
        $err = (string)($res['error'] ?? '');

        if ($status >= 200 && $status < 300 && $body !== '') {
            $decoded = json_decode($body, true);
            if (!is_array($decoded)) {
                $lastError = 'Respuesta HTTP 200 con JSON invalido del proveedor.';
                continue;
            }
            $choice = $decoded['choices'][0] ?? null;
            $finishReason = $choice['finish_reason'] ?? 'stop';
            $content = $choice['message']['content'] ?? '';

            if ($finishReason === 'length') {
                $lastError = 'La respuesta de la API quedo incompleta por limite de tokens (finish_reason=length).';
                $maxTokens = min(32000, (int)round($maxTokens * 1.5));
                continue;
            }

            $clean = trim((string)$content);
            $clean = preg_replace('/^```json\s*/i', '', $clean);
            $clean = preg_replace('/^```\s*/i', '', $clean);
            $clean = preg_replace('/\s*```$/', '', $clean);
            $parsed = json_decode($clean, true);

            if (!is_array($parsed)) {
                $lastError = 'El modelo devolvio contenido que no cumple con JSON valido.';
                continue;
            }

            return [
                'data' => $parsed,
                'usage' => $decoded['usage'] ?? ['prompt_tokens' => 0, 'completion_tokens' => 0, 'total_tokens' => 0],
                'finish_reason' => $finishReason,
            ];
        }

        $apiMsg = '';
        if ($body !== '') {
            $errJson = json_decode($body, true);
            $apiMsg = $errJson['error']['message'] ?? '';
        }
        $lastError = $apiMsg ?: ($err ?: "HTTP {$status}");

        // Solo reintentar en errores transitorios (rate limit o 5xx o fallo de red)
        $isRetryable = ($status === 429 || $status >= 500 || $status === 0);
        if (!$isRetryable || $attempt === $maxAttempts) {
            break;
        }
        if ($transport === null) {
            usleep($attempt * 400000);
        }
    }

    throw new RuntimeException("Fallo en OpenAI ({$model}): {$lastError}");
}

function sanitizeCleanText(string $text): string {
    $t = strip_tags($text);
    return trim($t);
}

function validateAndSanitizeActa(array $raw): array {
    $required = ['titulo_reunion', 'objeto', 'resumen', 'desarrollo', 'conclusiones', 'compromisos', 'observaciones_validacion'];
    foreach ($required as $key) {
        if (!array_key_exists($key, $raw)) {
            throw new RuntimeException("Esquema de acta incompleto: falta la clave '{$key}'.");
        }
    }
    if (!is_array($raw['desarrollo']) || !is_array($raw['conclusiones']) || !is_array($raw['compromisos']) || !is_array($raw['observaciones_validacion'])) {
        throw new RuntimeException('Esquema de acta invalido: tipos de arreglo incorrectos.');
    }

    $desarrollo = [];
    foreach ($raw['desarrollo'] as $sec) {
        if (!is_array($sec)) continue;
        $tit = sanitizeCleanText((string)($sec['titulo'] ?? ''));
        $cont = sanitizeCleanText((string)($sec['contenido'] ?? ''));
        if ($tit === '' && $cont === '') continue;
        $desarrollo[] = ['titulo' => $tit ?: 'Desarrollo temático', 'contenido' => $cont];
    }

    $conclusiones = [];
    foreach ($raw['conclusiones'] as $c) {
        $txt = sanitizeCleanText((string)$c);
        if ($txt !== '') $conclusiones[] = $txt;
    }

    $compromisos = [];
    foreach ($raw['compromisos'] as $comp) {
        if (!is_array($comp)) continue;
        $act = sanitizeCleanText((string)($comp['actividad'] ?? ''));
        if ($act === '') continue;
        $resp = sanitizeCleanText((string)($comp['responsable'] ?? ''));
        $fecha = sanitizeCleanText((string)($comp['fecha_cumplimiento'] ?? ($comp['fecha_entrega'] ?? '')));
        $compromisos[] = [
            'actividad' => $act,
            'responsable' => $resp !== '' ? $resp : 'Por definir',
            'fecha_cumplimiento' => $fecha !== '' ? $fecha : 'Por definir',
        ];
    }

    $observaciones = [];
    foreach ($raw['observaciones_validacion'] as $obs) {
        $txt = sanitizeCleanText((string)$obs);
        if ($txt !== '') $observaciones[] = $txt;
    }

    return [
        'titulo_reunion' => sanitizeCleanText((string)$raw['titulo_reunion']),
        'objeto' => sanitizeCleanText((string)$raw['objeto']),
        'resumen' => sanitizeCleanText((string)$raw['resumen']),
        'desarrollo' => $desarrollo,
        'conclusiones' => $conclusiones,
        'compromisos' => $compromisos,
        'observaciones_validacion' => $observaciones,
    ];
}

function formatActaToLegacyFields(array $acta): array {
    $blocks = [];

    if (!empty($acta['resumen'])) {
        $blocks[] = "RESUMEN DE LA REUNIÓN\n\n" . $acta['resumen'];
    }

    if (!empty($acta['desarrollo'])) {
        $devLines = ["DESARROLLO DE LA REUNIÓN"];
        foreach ($acta['desarrollo'] as $idx => $sec) {
            $num = $idx + 1;
            $tit = $sec['titulo'];
            if (!preg_match('/^\d+[\.\)]/', $tit)) {
                $tit = "{$num}. {$tit}";
            }
            $devLines[] = $tit . "\n" . $sec['contenido'];
        }
        $blocks[] = implode("\n\n", $devLines);
    }

    if (!empty($acta['conclusiones'])) {
        $concLines = ["CONCLUSIONES DE LA REUNIÓN"];
        foreach ($acta['conclusiones'] as $idx => $c) {
            $num = $idx + 1;
            $cClean = preg_replace('/^\d+[\.\)]\s*/', '', $c);
            $concLines[] = "{$num}. {$cClean}";
        }
        $blocks[] = implode("\n", $concLines);
    }

    $legacyCompromisos = [];
    foreach ($acta['compromisos'] as $c) {
        $f = $c['fecha_cumplimiento'] ?? '';
        $fechaVal = preg_match('/^\d{4}-\d{2}-\d{2}$/', $f) ? $f : '';
        $legacyCompromisos[] = [
            'actividad' => $c['actividad'],
            'responsable' => $c['responsable'] ?: 'Por definir',
            'fecha_entrega' => $fechaVal,
            'fecha_cumplimiento' => $f ?: 'Por definir',
        ];
    }

    return [
        'objeto_reunion' => $acta['objeto'],
        'desarrollo_conclusiones' => implode("\n\n", $blocks),
        'compromisos' => $legacyCompromisos,
    ];
}

function computeWeightedQualityScore(array $eval): array {
    $clamp = function ($v): float {
        $n = is_numeric($v) ? (float)$v : 0.0;
        return max(0.0, min(100.0, $n));
    };

    $fidelidad = $clamp($eval['fidelidad_transcripcion'] ?? 0);
    $cobertura = $clamp($eval['cobertura_temas'] ?? 0);
    $profundidad = $clamp($eval['profundidad_desarrollo'] ?? 0);
    $redaccion = $clamp($eval['calidad_redaccion'] ?? 0);
    $conclusiones = $clamp($eval['pertinencia_conclusiones'] ?? 0);
    $compromisos = $clamp($eval['precision_compromisos'] ?? 0);

    $score = round(
        $fidelidad * 0.30 +
        $cobertura * 0.25 +
        $profundidad * 0.15 +
        $redaccion * 0.10 +
        $conclusiones * 0.10 +
        $compromisos * 0.10,
        2
    );

    $criticos = [];
    if (!empty($eval['errores_criticos']) && is_array($eval['errores_criticos'])) {
        foreach ($eval['errores_criticos'] as $ec) {
            $t = sanitizeCleanText((string)$ec);
            if ($t !== '') $criticos[] = $t;
        }
    }

    $sinRespaldo = max(0, (int)($eval['afirmaciones_sin_respaldo'] ?? 0));
    $compIncorrectos = max(0, (int)($eval['compromisos_incorrectos'] ?? 0));
    $omitida = max(0, (int)($eval['info_omitida_entre_etapas'] ?? 0));

    if ($sinRespaldo > 0 && empty($criticos)) {
        $criticos[] = "Se detectaron {$sinRespaldo} afirmación(es) sin respaldo en la transcripción.";
    }
    if ($compIncorrectos > 0 && empty($criticos)) {
        $criticos[] = "Se detectaron {$compIncorrectos} compromiso(s) incorrecto(s) o no acordado(s).";
    }

    return [
        'puntuacion_total' => $score,
        'desglose' => [
            'fidelidad_transcripcion' => $fidelidad,
            'cobertura_temas' => $cobertura,
            'profundidad_desarrollo' => $profundidad,
            'calidad_redaccion' => $redaccion,
            'pertinencia_conclusiones' => $conclusiones,
            'precision_compromisos' => $compromisos,
        ],
        'indicadores_adicionales' => [
            'cobertura_proposito_integral' => $clamp($eval['cobertura_proposito_integral'] ?? $cobertura),
            'adecuacion_abstraccion_objeto' => $clamp($eval['adecuacion_abstraccion_objeto'] ?? $cobertura),
            'fidelidad_semantica' => $clamp($eval['fidelidad_semantica'] ?? $fidelidad),
            'conservacion_info_sustancial' => $clamp($eval['conservacion_info_sustancial'] ?? $cobertura),
            'redundancia_entre_secciones' => $clamp($eval['redundancia_entre_secciones'] ?? 0),
            'afirmaciones_sin_respaldo' => $sinRespaldo,
            'compromisos_incorrectos' => $compIncorrectos,
            'info_omitida_entre_etapas' => $omitida,
        ],
        'errores_criticos' => $criticos,
        'tiene_errores_criticos' => (!empty($criticos) || $sinRespaldo > 0 || $compIncorrectos > 0),
        'observaciones_mejora' => sanitizeCleanText((string)($eval['observaciones_mejora'] ?? '')),
    ];
}

function addTokenUsage(array &$acc, array $usage): void {
    $acc['prompt_tokens'] += (int)($usage['prompt_tokens'] ?? 0);
    $acc['completion_tokens'] += (int)($usage['completion_tokens'] ?? 0);
    $acc['total_tokens'] += (int)($usage['total_tokens'] ?? 0);
}

function runAnalystStage(string $transcript, array $ctx, array $config, array &$usage, ?callable $transport = null): array {
    $sysPrompt = loadActaPrompt('agente1_analista_v2') . "\n\n" . formatInstitutionalContextForPrompt($ctx);
    $chunks = segmentTranscriptWithOverlap($transcript, 12000, 500);
    $schema = getAnalistaJsonSchema();

    if (count($chunks) === 1) {
        $userPrompt = "Analiza la siguiente transcripción:\n\n" . wrapUntrustedTranscript($chunks[0]);
        $res = callOpenAIStructured($config['api_key'], $config['model_analyst'], $sysPrompt, $userPrompt, $schema, $config, $transport);
        addTokenUsage($usage, $res['usage']);
        return ['analysis' => $res['data'], 'chunks_count' => 1, 'chunk_analyses' => [$res['data']]];
    }

    $chunkAnalyses = [];
    $total = count($chunks);
    foreach ($chunks as $i => $chunk) {
        $num = $i + 1;
        $userPrompt = "Analiza el segmento {$num} de {$total} de una reunión extensa. Conserva marcas temporales y detalles específicos.\n\n"
            . wrapUntrustedTranscript($chunk);
        $res = callOpenAIStructured($config['api_key'], $config['model_analyst'], $sysPrompt, $userPrompt, $schema, $config, $transport);
        addTokenUsage($usage, $res['usage']);
        $chunkAnalyses[] = [
            'segmento' => $num,
            'analisis' => $res['data'],
        ];
    }

    // Consolidacion global (no concatenacion simple)
    $consolidatePrompt = "Consolida los análisis parciales de {$total} segmentos de una misma reunión en un único análisis global unificado. "
        . "Agrupa temas repetidos, elimina duplicidades, preserva decisiones y compromisos, conserva referencias temporales y señala contradicciones en datos_inciertos.\n\n"
        . "ANÁLISIS PARCIALES (JSON):\n" . json_encode($chunkAnalyses, JSON_UNESCAPED_UNICODE);

    $resGlobal = callOpenAIStructured($config['api_key'], $config['model_analyst'], $sysPrompt, $consolidatePrompt, $schema, $config, $transport);
    addTokenUsage($usage, $resGlobal['usage']);

    return ['analysis' => $resGlobal['data'], 'chunks_count' => $total, 'chunk_analyses' => $chunkAnalyses];
}

function generateInstitutionalActa(string $transcript, array $options = [], ?callable $transport = null): array {
    $cleanTranscript = sanitizeUntrustedTranscript($transcript);
    if ($cleanTranscript === '') {
        throw new InvalidArgumentException('La transcripción está vacía.');
    }

    $config = getActaEngineConfig();
    $modo = strtolower(trim((string)($options['modo'] ?? 'exhaustivo')));
    if (!in_array($modo, ['rapido', 'profesional', 'exhaustivo'], true)) {
        $modo = 'exhaustivo';
    }

    $ctx = normalizeInstitutionalContext($options['contexto_institucional'] ?? null);
    $ctxPrompt = formatInstitutionalContextForPrompt($ctx);

    $tStart = microtime(true);
    $usage = ['prompt_tokens' => 0, 'completion_tokens' => 0, 'total_tokens' => 0];
    $etapas = [];
    $actaSchema = getActaJsonSchema();
    $calidadInicial = null;
    $validadoAutomaticamente = false;
    $requiereRevisionHumana = false;

    $inputTokensEst = estimateTokens($cleanTranscript);
    $contextWindow = getModelContextWindow($config['model_writer']);

    // Si es modo rapido pero excede ventana de contexto segura, promover a analisis segmentado
    if ($modo === 'rapido' && $inputTokensEst > (int)($contextWindow * 0.6)) {
        $modo = 'profesional';
    }

    if ($modo === 'rapido') {
        $sys = loadActaPrompt('prompt_maestro_v2') . "\n\n" . $ctxPrompt;
        $usr = "Elabora el acta institucional completa a partir de la siguiente transcripción:\n\n"
            . wrapUntrustedTranscript($cleanTranscript);
        $res = callOpenAIStructured($config['api_key'], $config['model_writer'], $sys, $usr, $actaSchema, $config, $transport);
        addTokenUsage($usage, $res['usage']);
        $acta = validateAndSanitizeActa($res['data']);
        $etapas[] = 'redaccion_rapida';
        $calidad = null;
    } else {
        // Etapa 1: Agente Analista
        $analystOut = runAnalystStage($cleanTranscript, $ctx, $config, $usage, $transport);
        $analysisJson = json_encode($analystOut['analysis'], JSON_UNESCAPED_UNICODE);
        $etapas[] = 'analisis_reunion';

        // Preparar respaldo de transcripcion acotado a la ventana de contexto del Redactor
        $maxBackupChars = (int)floor($contextWindow * 0.45 * 3.5);
        $transcriptBackup = safeStrlen($cleanTranscript) > $maxBackupChars
            ? safeSubstr($cleanTranscript, 0, $maxBackupChars) . "\n[... transcripción extensa respaldada en análisis consolidado ...]"
            : $cleanTranscript;

        // Etapa 2: Agente Redactor Institucional
        $sysWriter = loadActaPrompt('agente2_redactor_v2') . "\n\n" . $ctxPrompt;
        $usrWriter = "ANÁLISIS ESTRUCTURADO DEL AGENTE 1 (JSON):\n{$analysisJson}\n\n"
            . "RESPALDO DE TRANSCRIPCIÓN ORIGINAL:\n" . wrapUntrustedTranscript($transcriptBackup);
        $resWriter = callOpenAIStructured($config['api_key'], $config['model_writer'], $sysWriter, $usrWriter, $actaSchema, $config, $transport);
        addTokenUsage($usage, $resWriter['usage']);
        $acta = validateAndSanitizeActa($resWriter['data']);
        $etapas[] = 'redaccion_institucional';
        $calidad = null;

        // Etapa 3: Agente Auditor Documental + Evaluador de Calidad (solo modo exhaustivo)
        if ($modo === 'exhaustivo') {
            $sysAuditor = loadActaPrompt('agente3_auditor_v2') . "\n\n" . $ctxPrompt;
            $usrAuditor = "ANÁLISIS DEL AGENTE 1:\n{$analysisJson}\n\n"
                . "BORRADOR DEL ACTA (AGENTE 2):\n" . json_encode($acta, JSON_UNESCAPED_UNICODE) . "\n\n"
                . "TRANSCRIPCIÓN ORIGINAL:\n" . wrapUntrustedTranscript($transcriptBackup);
            $resAuditor = callOpenAIStructured($config['api_key'], $config['model_auditor'], $sysAuditor, $usrAuditor, $actaSchema, $config, $transport);
            addTokenUsage($usage, $resAuditor['usage']);
            $acta = validateAndSanitizeActa($resAuditor['data']);
            $etapas[] = 'auditoria_documental';

            // Evaluacion automatica de calidad (post-auditoria)
            $calidad = evaluateActaQuality($transcriptBackup, $acta, $config, $usage, $transport);
            $calidadInicial = $calidad;
            $etapas[] = 'evaluacion_calidad';

            $attempts = 0;
            while (
                $attempts < $config['max_correction_attempts'] &&
                ($calidad['puntuacion_total'] < $config['quality_threshold'] || $calidad['tiene_errores_criticos'])
            ) {
                $attempts++;
                $usrFix = "CORRECCIÓN SELECTIVA: modifica ÚNICAMENTE las secciones con deficiencias concretas y conserva intactas las secciones correctas.\n\n"
                    . "EVALUACIÓN DE CALIDAD (Puntuación: {$calidad['puntuacion_total']}/100):\n"
                    . json_encode($calidad, JSON_UNESCAPED_UNICODE) . "\n\n"
                    . "ACTA A CORREGIR:\n" . json_encode($acta, JSON_UNESCAPED_UNICODE) . "\n\n"
                    . "ANÁLISIS DEL AGENTE 1:\n{$analysisJson}\n\n"
                    . "TRANSCRIPCIÓN ORIGINAL:\n" . wrapUntrustedTranscript($transcriptBackup);
                $resFix = callOpenAIStructured($config['api_key'], $config['model_auditor'], $sysAuditor, $usrFix, $actaSchema, $config, $transport);
                addTokenUsage($usage, $resFix['usage']);
                $acta = validateAndSanitizeActa($resFix['data']);
                $etapas[] = "correccion_automatica_{$attempts}";

                // Reevaluacion obligatoria del documento corregido
                $calidad = evaluateActaQuality($transcriptBackup, $acta, $config, $usage, $transport);
                $etapas[] = "reevaluacion_calidad_{$attempts}";
            }

            $validadoAutomaticamente = ($calidad['puntuacion_total'] >= $config['quality_threshold']) && !$calidad['tiene_errores_criticos'];
            $requiereRevisionHumana = !$validadoAutomaticamente;
        }
    }

    $legacy = formatActaToLegacyFields($acta);
    $tiempoMs = (int)round((microtime(true) - $tStart) * 1000);

    return [
        'objeto_reunion' => $legacy['objeto_reunion'],
        'desarrollo_conclusiones' => $legacy['desarrollo_conclusiones'],
        'compromisos' => $legacy['compromisos'],
        'structured' => $acta,
        'observaciones_validacion' => $acta['observaciones_validacion'],
        'calidad_inicial' => $calidadInicial,
        'calidad' => $calidad,
        'validado_automaticamente' => $validadoAutomaticamente,
        'requiere_revision_humana' => $requiereRevisionHumana,
        'modo' => $modo,
        'modelo' => $config['model_writer'],
        'etapas' => $etapas,
        'tokens_estimados_entrada' => $inputTokensEst,
        'uso_tokens' => $usage,
        'tiempo_ms' => $tiempoMs,
    ];
}

function evaluateActaQuality(string $transcript, array $acta, array $config, array &$usage, ?callable $transport = null): array {
    $sysEval = loadActaPrompt('evaluador_calidad_v2');
    $usrEval = "ACTA GENERADA (JSON):\n" . json_encode($acta, JSON_UNESCAPED_UNICODE) . "\n\n"
        . "TRANSCRIPCIÓN ORIGINAL:\n" . wrapUntrustedTranscript($transcript);
    $resEval = callOpenAIStructured(
        $config['api_key'],
        $config['model_evaluator'],
        $sysEval,
        $usrEval,
        getEvaluacionJsonSchema(),
        $config,
        $transport
    );
    addTokenUsage($usage, $resEval['usage']);
    return computeWeightedQualityScore($resEval['data']);
}

function regenerateActaSection(
    string $seccion,
    string $transcript,
    array $actaActual,
    array $options = [],
    ?callable $transport = null
): array {
    $cleanTranscript = sanitizeUntrustedTranscript($transcript);
    if ($cleanTranscript === '') {
        throw new InvalidArgumentException('Se requiere la transcripción original para regenerar la sección.');
    }

    $config = getActaEngineConfig();
    $ctx = normalizeInstitutionalContext($options['contexto_institucional'] ?? null);
    $sys = loadActaPrompt('regenerar_seccion_v2') . "\n\n" . formatInstitutionalContextForPrompt($ctx);

    $contextWindow = getModelContextWindow($config['model_writer']);
    $maxChars = (int)floor($contextWindow * 0.5 * 3.5);
    $tSlice = safeStrlen($cleanTranscript) > $maxChars
        ? safeSubstr($cleanTranscript, 0, $maxChars)
        : $cleanTranscript;

    $usr = "SECCIÓN A REGENERAR: {$seccion}\n\n"
        . "CONTEXTO ACTUAL DEL ACTA:\n" . json_encode($actaActual, JSON_UNESCAPED_UNICODE) . "\n\n"
        . "TRANSCRIPCIÓN ORIGINAL:\n" . wrapUntrustedTranscript($tSlice);

    $usage = ['prompt_tokens' => 0, 'completion_tokens' => 0, 'total_tokens' => 0];
    $res = callOpenAIStructured(
        $config['api_key'],
        $config['model_writer'],
        $sys,
        $usr,
        getSeccionJsonSchema($seccion),
        $config,
        $transport
    );
    addTokenUsage($usage, $res['usage']);

    return [
        'seccion' => $seccion,
        'resultado' => $res['data'],
        'uso_tokens' => $usage,
    ];
}
