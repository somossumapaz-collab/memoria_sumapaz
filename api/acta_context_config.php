<?php
/**
 * Configuracion de contexto institucional por proyecto para generacion de actas.
 * El contexto sirve unicamente como apoyo interpretativo, nunca como fuente de hechos.
 */

function getDefaultActaInstitutionalContext(): array {
    return [
        'entidad' => 'Alcaldía Local de Sumapaz',
        'proyecto' => '2315 – Somos Sumapaz',
        'ambito_territorial' => 'Localidad rural de Sumapaz, Bogotá D. C.',
        'terminologia' => [
            'Productores campesinos',
            'Beneficiarios',
            'Veredas',
            'Centros de acopio de Betania y San Juan',
            'Padrinos',
            'Estudios de mercado',
            'Seguimiento contractual',
            'Insumos agropecuarios',
            'Matrices de seguimiento',
            'Entregas de elementos',
            'Formalización de entregas',
            'Fortalecimiento productivo',
            'Comercialización',
            'Vigencia contractual',
            'Contratistas',
            'Profesionales de apoyo',
            'Gestión documental',
            'ORFEO',
        ],
    ];
}

function ctxSafeSubstr(string $s, int $start, int $len): string {
    if (function_exists('mb_substr')) {
        return mb_substr($s, $start, $len, 'UTF-8');
    }
    return substr($s, $start, $len);
}

function normalizeInstitutionalContext($customContext = null): array {
    $base = getDefaultActaInstitutionalContext();
    if (!is_array($customContext)) {
        return $base;
    }

    foreach (['entidad', 'proyecto', 'ambito_territorial'] as $key) {
        if (isset($customContext[$key]) && is_string($customContext[$key])) {
            $val = trim(strip_tags($customContext[$key]));
            if ($val !== '') {
                $base[$key] = ctxSafeSubstr($val, 0, 200);
            }
        }
    }

    if (isset($customContext['terminologia'])) {
        $terms = is_array($customContext['terminologia'])
            ? $customContext['terminologia']
            : preg_split('/[,;\n]+/', (string)$customContext['terminologia']);

        $cleanTerms = [];
        foreach ($terms as $term) {
            $t = trim(strip_tags((string)$term));
            if ($t !== '') {
                $cleanTerms[] = ctxSafeSubstr($t, 0, 100);
            }
            if (count($cleanTerms) >= 50) {
                break;
            }
        }
        if (!empty($cleanTerms)) {
            $base['terminologia'] = array_values(array_unique($cleanTerms));
        }
    }

    return $base;
}

function formatInstitutionalContextForPrompt(array $ctx): string {
    $terms = implode(', ', $ctx['terminologia'] ?? []);
    return "CONTEXTO INSTITUCIONAL DE REFERENCIA (solo apoyo interpretativo, NO inventar hechos a partir de este bloque):\n"
        . "- Entidad: " . ($ctx['entidad'] ?? 'Alcaldía Local de Sumapaz') . "\n"
        . "- Proyecto: " . ($ctx['proyecto'] ?? '2315 – Somos Sumapaz') . "\n"
        . "- Ámbito territorial: " . ($ctx['ambito_territorial'] ?? 'Localidad rural de Sumapaz, Bogotá D. C.') . "\n"
        . "- Terminología frecuente del dominio: " . $terms;
}
