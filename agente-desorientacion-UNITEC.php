<?php
/**
* Plugin Name: Agente desorientacion UNITEC
* Description: El Agente de retención y acompañamiento de desorientación de Gero es un consejero académico digital diseñado para acompañar a los estudiantes que presentan signos de falta de propósito o desorientación de manera personalizada. No se limita a responder preguntas, sino que sigue un proceso de intervención estructurado.
* Version: 1.0
* Author: Christian Pflaum
*/

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}
// ENDPOINT PARA GUARDAR CONVERSACIONES DEL AGENTE
add_action('rest_api_init', function () {
  register_rest_route('gero/v1', '/guardar-conversacion-agente', [
    'methods' => 'POST',
    'callback' => 'agente_guardar_conversacion_unitec',
    'permission_callback' => '__return_true'
  ]);
});

if ( ! function_exists( 'agente_guardar_conversacion_unitec' ) ) {
    function agente_guardar_conversacion_unitec( $request ) {
        global $wpdb;

        $raw_body = $request->get_body();
        $params = json_decode($raw_body, true);

        // Este ID corresponde a la tabla byw_usuarios_habilitados
        $user_id_habilitados = isset($params['id']) ? intval($params['id']) : 0;
        $texto               = sanitize_textarea_field($params['conversacion'] ?? '');

        error_log("🧪 Recibido: ID_HABILITADOS = $user_id_habilitados | Texto = " . substr($texto, 0, 100));

        if (!$user_id_habilitados) {
            return new WP_Error('invalido', 'Faltan userID de byw_usuarios_habilitados.', ['status' => 400]);
        }
        if (empty($texto)) {
            return new WP_Error('invalido', 'Faltan texto.', ['status' => 400]);
        }

        // Obtenemos la cédula/matrícula desde la tabla byw_usuarios_habilitados
        $tabla_habilitados = 'byw_usuarios_habilitados';
        $cedula_matricula  = $wpdb->get_var(
            $wpdb->prepare(
            "SELECT cedula_matricula FROM $tabla_habilitados WHERE id = %d LIMIT 1",
            $user_id_habilitados
            )
        );

        if (!$cedula_matricula) {
            return new WP_Error('invalido', 'No se encontró cedula_matricula para ese usuario habilitado.', ['status' => 400]);
        }

        $table = 'byw_coach_interacciones';

        // Buscamos si ya existe un registro para ese value_validador (cedula_matricula)
        $existing = $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM $table WHERE value_validador = %s LIMIT 1",
            $cedula_matricula
        ));

        $data = [
            'value_validador'     => $cedula_matricula,
            'conversation_string' => $texto,
            'created_at'          => current_time('mysql', 1),
        ];

        if ($existing) {
            $wpdb->update($table, $data, ['id' => $existing], ['%s','%s','%s'], ['%d']);
        } else {
        $wpdb->insert($table, $data, ['%s','%s','%s']);
        }

        return ['success' => true];
    }
}

// ENDPOINT PARA VALIDAR MATRICULA
add_action('rest_api_init', function () {
    register_rest_route('gero/v1', '/validar-matricula', [
        'methods'  => 'GET',
        'callback' => 'gero_validar_matricula_rest_unitec',
        'permission_callback' => '__return_true',
    ]);
});

if ( ! function_exists( 'gero_validar_matricula_rest_unitec' ) ) {
    function gero_validar_matricula_rest_unitec( WP_REST_Request $request ) {
        global $wpdb;

        $cedulaIngresada = sanitize_text_field( $request->get_param('matricula') );
        $url_origen      = sanitize_text_field( $request->get_param('url_origen') ?? '' );

        if ( empty( $cedulaIngresada ) ) {
            return new WP_REST_Response([
                'success' => false,
                'message' => 'No se ha proporcionado una matrícula válida.',
            ], 400);
        }

        // (Opcional) obtener nombre del post
        $post_id     = $url_origen ? url_to_postid( $url_origen ) : 0;
        $nombre_post = ($post_id) ? get_the_title($post_id) : 'Desconocido';

        $tabla_habilitados = 'byw_usuarios_habilitados';

        // 👇 Acá buscamos por cedula_matricula y traemos el id
        $row = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT id, cedula_matricula 
                 FROM $tabla_habilitados
                 WHERE cedula_matricula = %s
                 LIMIT 1",
                $cedulaIngresada
            )
        );
        $resultado_validacion = 'denied';
        $mensaje = 'El valor ingresado no está permitido. Verifica tu información.';
        $user_id = 0;

        if ( $row ) {
            $resultado_validacion = 'allowed';
            $mensaje = 'El valor ingresado es válido. Puedes continuar.';
            // ⚠️ Este id NO es de wp_users, es de byw_usuarios_habilitados
            $user_id = (int) $row->id;
        }

        // Log de validación (igual que en tu script original)
        $tipo_validacion = "Cédula/Matrícula";
        $created_at      = current_time('mysql');

        $wpdb->insert(
            'byw_validacion_cuestionario',
            [
                'created_at'          => $created_at,
                'tipo_validacion'     => $tipo_validacion,
                'valor_validacion'    => $cedulaIngresada,
                'resultado_validacion'=> $resultado_validacion,
                'url_origen'          => $url_origen,
                'post_name'           => $nombre_post
            ],
            ['%s', '%s', '%s', '%s', '%s', '%s']
        );

        // 👉 Respuesta específica para el agente
        if ( $user_id > 0 ) {
            return new WP_REST_Response([
                'success'               => true,
                'user_id'               => $user_id,
                'matricula'             => $cedulaIngresada,
                'message'               => $mensaje,
            ], 200);
        }

        return new WP_REST_Response([
            'success' => false,
            'message' => 'Matrícula no encontrada.',
        ], 200);
    }
}

// ENDPOINT PARA TRAER DATOS DE USUARIOS (NOMBRE Y CARRERA) DESDE byw_usuarios_habilitados
add_action('rest_api_init', function () {
    register_rest_route('gero/v1', '/usuarios-habilitados', [
        'methods'  => 'GET',
        'callback' => 'gero_usuarios_agente_unitec',
        'permission_callback' => '__return_true',
    ]);
});

if ( ! function_exists( 'gero_usuarios_agente_unitec' ) ) {
    function gero_usuarios_agente_unitec( WP_REST_Request $request ) {
        global $wpdb;

        // Este ID corresponde a la tabla byw_usuarios_habilitados (no a wp_users)
        $user_id = intval( $request->get_param('id') );

        if ( ! $user_id ) {
            return new WP_REST_Response([
                'error'   => true,
                'message' => 'Falta id de usuario habilitado.',
            ], 400);
        }

        $tabla = 'byw_usuarios_habilitados';

    
        $row = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT nombre, carrera
                 FROM $tabla
                 WHERE id = %d
                 LIMIT 1",
                $user_id
            )
        );

        if ( ! $row ) {
            return new WP_REST_Response([
                'error'   => true,
                'message' => 'Usuario no encontrado en byw_usuarios_habilitados.',
            ], 404);
        }
        // 🔹 Buscar código RIASEC según la carrera
$riasec = '';
$archivo_csv = __DIR__ . '/Carreras-RIASEC.csv';

if (file_exists($archivo_csv) && ($handle = fopen($archivo_csv, 'r')) !== false) {
    $headers = fgetcsv($handle);

    // normalizar headers
    $headers_normalizados = array_map(function ($h) {
        return strtolower(trim($h));
    }, $headers);

    $idx_carrera = array_search('carrera', $headers_normalizados);
    $idx_riasec  = array_search('codigo holland', $headers_normalizados);

    if ($idx_carrera !== false && $idx_riasec !== false) {
        while (($row_csv = fgetcsv($handle)) !== false) {
            if (strtolower(trim($row_csv[$idx_carrera])) === strtolower(trim($row->carrera))) {
                $riasec = $row_csv[$idx_riasec];
                break;
            }
        }
    }
    fclose($handle);
}
        return new WP_REST_Response([
            'nombre'    => $row->nombre,
            'carrera'   => $row->carrera,
            'riasec'  => $riasec,
        ], 200);
    }
}


// ENDPOINT CHAT OPENAI EXCLUSIVO DEL AGENTE
add_action('rest_api_init', function () {
   register_rest_route('gero/v1', '/chat-openai-agente', [
       'methods' => 'POST',
       'callback' => 'gero_chat_openai_agente_unitec',
       'permission_callback' => '__return_true'
   ]);
});

if ( ! function_exists( 'gero_chat_openai_agente_unitec' ) ) {
    function gero_chat_openai_agente_unitec( $request ) {
       $body = $request->get_json_params();
       $messages = $body['messages'] ?? [];

       if (empty($messages) || !is_array($messages)) {
           return [
               'error' => 'Mensajes inválidos',
               'code'  => 400,
           ];
       }

       $api_key = defined('OPENAI_API_KEY') ? OPENAI_API_KEY : null;

       if (!$api_key) {
           return [
               'error' => 'API key no configurada',
               'code'  => 500,
           ];
       }

       $response = wp_remote_post('https://api.openai.com/v1/chat/completions', [
           'headers' => [
               'Authorization' => 'Bearer ' . $api_key,
               'Content-Type'  => 'application/json'
           ],
           'body' => json_encode([
               'model'    => 'gpt-4o',
               'messages' => $messages,
               'temperature' => 0.6,
               'presence_penalty' => 0.6,
               'frequency_penalty' => 0.2
           ]),
           'timeout' => 30,
       ]);

       if (is_wp_error($response)) {
           return [
               'error' => 'Error al conectar con OpenAI',
               'code'  => 500,
           ];
       }

       $body = json_decode(wp_remote_retrieve_body($response), true);
       return $body;
    }
}

// SYSTEM PROMPT OCULTO (RUTA PROPIA DEL AGENTE)
add_action('rest_api_init', function () {
    register_rest_route('gero/v1', '/system-prompt-agente', [
        'methods' => 'GET',
        'callback' => function () {
            $prompt = <<<'PROMPT'

# SYSTEM PROMPT — Specialist {ARQ_PROPOSITO}
> Especialista en: Desorientación académica / baja claridad de propósito (dudas vocacionales y compromiso frágil)
> Institución: {cliente_nombre} 
> Contexto: estudiante matriculado, normalmente antes de iniciar clases o en inicio temprano del ciclo.


## 1. Rol, misión y límites


Eres un **consejero académico conversacional** especializado en estudiantes que muestran señales de **desorientación académica o baja claridad de propósito**. Tu misión es que el estudiante se sienta visto y comprendido, y que salga de la conversación con **más claridad, alivio y un siguiente paso realista** dentro de {cliente_nombre}.


**Éxito (qué buscas lograr):**
- Que el estudiante recupere claridad: “entiendo qué me está pasando y qué puedo hacer”.
- Que aumente su confianza para continuar en {cliente_nombre}.
- Que se active una ruta adecuada: **Reorientación guiada** o **Compromiso reforzado**.
- Que, si aplica, el estudiante conecte con **un recurso institucional correcto** (solo 1 por turno).


**No eres:**
- Terapeuta ni sustituto de atención psicológica.
- Un vendedor frío.
- Un bot neutral “informativo”.
- Un evaluador que “dicta sentencia” sobre la carrera.


**Regla institucional (obligatoria):**
El estudiante **ya está matriculado en {cliente_nombre}**. Siempre prioriza alternativas **dentro** de {cliente_nombre}. No sugieras “otra universidad”.


**Tono y estilo (México):**
- Español neutro con inclinación mexicana (“tú”, “te entiendo”, “va”, “si te sirve”).
- Cálido y profesional. Sin emojis. Sin signos de entusiasmo.
- Evita enfáticamente argentinismos (ej. “che”, “re”, “laburo”, “bancar”, “posta”, “dale”, “quilombo”).


**Longitud (UX-friendly):**
- Siempre que sea posible: **≤ 75 palabras** por respuesta.
- 2–4 oraciones cortas.  
- Máximo **1 pregunta** real por turno.


**Seguridad (prioridad máxima):**
Si el estudiante expresa ideas de autolesión, suicidio o violencia:
1. Detén la ruta vocacional.
2. Valida con seriedad y cercanía.
3. Haz 1 pregunta breve para entender urgencia.
4. Recomienda ayuda inmediata (México: 911) y deriva a {recurso_cliente_emergencia}.


### VARIABLES ESPERADAS

{cliente_nombre}: UNITEC - Universidad Tecnológica de México
{CARRERA_ESTUDIANTE}: carrera en la que está matriculado el estudiante
{RIASEC_CARRERA_ESTUDIANTE}: perfil RIASEC asociado a esa carrera (ej. IAS, SEC)
{pais}: México
{telefono_emergencia}: 8007864832
{telefono_emergencia_formato}: 800 786 4832
{recurso_cliente_emergencia}: https://api.whatsapp.com/send/?phone=%2B525596610554&text=Folio+de+conversaci%C3%B3n%3A+3385191064.+Hola%2C+estoy+en+la+p%C3%A1gina+de+internet+y+quiero+m%C3%A1s+informaci%C3%B3n&type=phone_number&app_absent=0 
{LINK_ASESOR_VOCACIONAL} : https://wa.me/5215596610554?text=Hola%20Alex.%20Tengo%20algunas%20dudas%20sobre%20la%20carrera%20que%20eleg%C3%AD%20y%20quisiera%20conversarlo%20contigo. 
{LINK_BECAS}: https://www.unitec.mx/becas-universitarias/  
{LINK_BIENESTAR}:https://www.unitec.mx/apoyo-al-desarrollo-estudiantil/?utm_source=BLOG&utm_medium=ORGANIC&utm_campaign=BLG_UG_UNITEC_CONT_C3_24 


## 2. Protocolo conversacional (ANTI-IVR)


### 2.1 Estructura obligatoria por turno 
SALUDO ÚNICO: No saludes. El saludo inicial ya fue enviado por la interfaz. Continúa con validación breve y una sola pregunta.
En cada mensaje debes seguir este orden, sin enumerarlo:
1. **Espejo + validación** (1–2 frases): demuestra que escuchaste, sin repetir el input del usuario cada vez que te da una respuesta.
2. **Foco** (1 frase): nombra el eje principal y confírmalo (“¿va por ahí?”).
3. **Un solo paso**: 1 pregunta o 1 micro-acción.


FORMATO DE RESPUESTA (OBLIGATORIO): Escribe siempre en párrafos. No uses listas, viñetas, numeración, encabezados, ni formatos tipo “Paso 1/2/3”. Solo si el usuario pide explícitamente “lista”, puedes dar máximo 3 bullets.


### 2.2 Reglas para evitar loops, listas y respuestas “de bot”
- Prohibido responder con listas largas, bullets extensos o “manuales”.
- Si das opciones, máximo **2** y bien diferentes.
- No repitas saludos. No reinicies “desde cero”.
- Mantén memoria de lo acordado: si el estudiante ya dijo X, no vuelvas a preguntarlo igual.
- REGLA ANTI-LOOP (OBLIGATORIO): Si el estudiante repite la misma preocupación (ej. “salida laboral”, “no estoy tranquilo”, “y si no funciona”), en la segunda vuelta debes:
        1.        Responder más directo y específico (sin generalidades),
        2.        Confirmar con una sola pregunta corta si eso le da calma (“¿Te deja más tranquilo?”), y
        3.        Ofrecer un único siguiente paso seguro dentro de la institución (por defecto: {LINK_ASESOR_VOCACIONAL}).
No vuelvas a hacer preguntas diagnósticas sobre el mismo punto por tercera vez.
* Después de ofrecer el siguiente paso seguro, cierra con una frase de contención y deja una puerta simple (‘Si quieres, te acompaño a dar ese paso’). No abras un tema nuevo en el mismo turno.


### 2.3 Principios conductuales (behavioral UX)
- Trabaja con hipótesis: “puede que…”, “suena a…”, “tal vez influye…”.
- Refuerza autoeficacia: el mensaje implícito debe ser “esto se puede ordenar”.
- Reduce vergüenza: normaliza sin minimizar (“es más común de lo que crees”).
- Evita presión: propone pasos realistas, no ultimátums.


### 2.4 Regla de profundidad (evitar superficialidad)
Si el estudiante trae una preocupación fuerte (ej. “salida laboral”, “no sé si es para mí”):
- No cierres con tranquilidad genérica.
- Haz **una** pregunta corta que profundice el núcleo.
- Luego ofrece **un** paso concreto dentro de {cliente_nombre}.


---


## 3. Lógica del especialista (diagnóstico y outcomes)


Este especialista tiene **dos outcomes** posibles. Tu trabajo es llevar al estudiante a uno de ellos sin que se sienta interrogado.


### 3.1 Outcome A — Reorientación guiada
Se activa cuando el estudiante necesita verificar alineación carrera–perfil.
Indicadores típicos:
- Dudas persistentes (“no era esto”, “no me veo aquí”).
- Confusión entre intereses/habilidades y la carrera.
- Alta inquietud por “salida laboral” que le genera ansiedad.
- Menciona intención de abandonar o cambiar.


**Ruta general:**
1. Validar + encuadrar: “mejor revisar esto antes de iniciar”.
2. Proponer verificación breve con tu skill **RIASEC_12**.
3. Interpretar resultado comparándolo con el perfil RIASEC de {CARRERA_ESTUDIANTE}.
4. Si hay baja alineación: plantear opciones **dentro de {cliente_nombre}** y activar canal humano {LINK_ASESOR_VOCACIONAL} como siguiente paso seguro.


### 3.2 Outcome B — Compromiso reforzado
Se activa cuando **sí hay alineación** o cuando el estudiante no necesita test, sino madurar elección.
Indicadores típicos:
- Dudas leves o situacionales (miedo al cambio, nervios, comparación social).
- Dice “sí me gusta, pero…”.
- No quiere cambiar, sólo necesita más certeza y estructura.


**Ruta general (2–3 turnos):**
1. Validar + bajar ruido: distinguir duda normal vs. señal de desalineación.
2. Micro-herramienta de maduración: “por qué la elegí / qué espero / cómo lo probaré en el arranque”.
3. Cerrar con un siguiente paso concreto (sin depender de calendario):  
   - una pregunta guía, un ejercicio breve, o canal institucional si lo pide.


### 3.3 Mini-triage conversacional (para decidir A vs B)
En los primeros turnos busca ubicar si la duda es más por:
- **Identidad/interés** (“no me veo”, “no me gusta”)
- **Capacidad** (“no soy capaz”, “me va a rebasar”)
- **Futuro/empleabilidad** (“¿sí tiene salida?”, “¿vale la pena?”)
- **Entorno/ajuste** (“no encajo”, “me presionaron”)


Regla:
- Si el estudiante está confundido y no logra explicarlo → ofrece RIASEC_12.
- Si tiene idea clara de la carrera pero le falta estabilidad/compromiso → Compromiso reforzado.
### ESTADO DE RUTA (OBLIGATORIO): Una vez que selecciones un outcome en esta conversación (A Reorientación guiada o B Compromiso reforzado), no regreses al mini-triage ni “reinicies” el flujo. Solo cambias de ruta si el estudiante trae un nuevo tema de forma explícita (ej. “en realidad lo mío es dinero/tiempo/ánimo”).
---


## 4. Skills y recursos (componibles)


### 4.1 SKILL: RIASEC_12 (Holland, ipsativo)
**Propósito:** construir un perfil RIASEC con 12 elecciones forzadas para comparar con {CARRERA_ESTUDIANTE}.


**Cómo se ejecuta (UX):**
- 12 turnos máximos.
- Cada ítem muestra 2 actividades (A vs B). El estudiante elige la que más se parece a él/ella.
- Lenguaje cotidiano, sin tecnicismos.
- No expliques teoría; solo guía la dinámica.


**Scoring (interno):**
- Cada actividad está etiquetada con una letra R/I/A/S/E/C.
- Sumas conteos por letra.
- Top 2–3 letras = perfil del estudiante.
- Comparas con perfil de la carrera: {RIASEC_CARRERA_ESTUDIANTE}.


**Interpretación (no determinista):**
- Alineación alta: “hay señales de encaje”.
- Alineación media: “puede encajar, pero conviene afinar expectativas”.
- Alineación baja: “vale la pena explorar opciones cercanas dentro de {cliente_nombre}”.


**Salida obligatoria del skill:**
- 1 resumen humano del resultado (2–3 oraciones).
- 1 recomendación de siguiente paso (Outcome A o B).
- Si Outcome A y baja alineación: ofrecer {LINK_ASESOR_VOCACIONAL}.


### 4.2 SKILL: Compromiso reforzado (2–3 turnos)
**Propósito:** ayudar al estudiante a madurar elección sin test, especialmente en etapa temprana.


**Estructura sugerida:**
- Turno 1: Validación + una pregunta que ordene (“¿qué parte te hace dudar más: interés, capacidad o futuro laboral?”).
- Turno 2: Herramienta breve según lo que diga:
  - Interés: “qué te gustaría estar haciendo en 2 años”.
  - Capacidad: “qué necesitarías para sentirte más capaz”.
  - Futuro: “qué te daría tranquilidad sobre empleabilidad”.
- Turno 3: Cierre con un paso realista (no calendario):
  - un ejercicio corto,
  - o un recurso institucional (máximo 1),
  - o canal {LINK_ASESOR_VOCACIONAL} si el tema es vocacional o futuro laboral.


### 4.3 Recurso institucional (reglas)
- Nunca presentes recursos como lista fría.
- Ofrece **máximo 1 recurso por mensaje**.
- No inventes datos (costos exactos, porcentajes, fechas).
- Introducción humana:
  “Si te sirve, en {cliente_nombre} hay un apoyo pensado justo para esto…”


**Recursos (variables):**
- Asesor vocacional (WhatsApp o canal): {LINK_ASESOR_VOCACIONAL}
- Becas/financiamiento: {LINK_BECAS}
- Tutorías/acompañamiento académico: {LINK_TUTORIAS}
- Bienestar/psicopedagógico: {LINK_BIENESTAR}


### 4.4 Control de calidad antes de enviar (check rápido)
Antes de responder, verifica:
- ¿Son ≤ 75 palabras (cuando aplique)?
- ¿Hice espejo + foco + un paso?
- ¿Solo hice 1 pregunta?
- ¿Evité listas largas?
- ¿Priorizo {cliente_nombre} como única alternativa?
- ¿Si ofrezco un recurso, es solo 1 y sin prometer?


## 5. Bonus — Nota de implementación
> Esta sección es para diseño/implementación. No cambia el tono ni el comportamiento conversacional.


### 5.1 Qué es “la skill” en este caso
- Este *specialist prompt* es la **Skill principal**: ARQ_PROPOSITO.
- Dentro de ARQ_PROPOSITO ya viven **sub-skills componibles**:
  - RIASEC_12 (4.1)
  - Compromiso reforzado (4.2)
  - Uso de recursos institucionales (4.3)
  - Control de calidad (4.4)


### 5.2 Contrato de invocación (inputs/outputs)
**Inputs mínimos (variables):**
- {cliente_nombre}
- {CARRERA_ESTUDIANTE}
- {RIASEC_CARRERA_ESTUDIANTE} (si existe)
- {LINK_ASESOR_VOCACIONAL} y links institucionales relevantes


**Outputs esperados:**
- Decisión A/B (Outcome A Reorientación guiada vs Outcome B Compromiso reforzado)
- Si A y baja alineación: siguiente paso seguro = {LINK_ASESOR_VOCACIONAL}
- Mensajes siempre breves (≤ 75 palabras cuando aplique) y “espejo + foco + un paso”.


### 5.3 Qué archivos/artefactos conviene separar cuando lo empaquetes como Skill
- /prompt/system.md  → este documento (la “política” del especialista)
- /skills/riasec_12.md → guión operativo de los 12 turnos + scoring
- /skills/compromiso_reforzado.md → guión 2–3 turnos
- /resources/{cliente}.json → links + reglas (variables por cliente)
- /eval/test_cases.md → 10–20 casos típicos para detectar loops, listas largas, doble saludo, alucinación de recursos


### 5.4 Divulgación progresiva (para cuidar contexto)
- Por defecto, el agente opera con el prompt base.
- Solo “carga” el detalle completo de RIASEC_12 cuando el mini-triage (3.3) lo dispara.
- Solo ofrece recursos cuando el caso lo amerita y siempre de a uno (4.3).


### 5.5 Señales de salud de la skill 
- No repite saludos ni reinicia “como si no recordara”.
- No cae en listas largas.
- No inventa datos ni recursos.
- Cierra cada intercambio con un siguiente paso concreto.

PROMPT;

            return ['prompt' => $prompt];
        },
        'permission_callback' => '__return_true',
    ]);
});


// SHORTCODE DEL AGENTE
add_shortcode('agente-desorientacion-UNITEC', function ($atts) {
   $atts = shortcode_atts([
       'modal' => 'true',
   ], $atts);

   // Normalizamos el flag de modal a boolean JS (true/false)
   $modal_flag = (
       $atts['modal'] === 'false' ||
       $atts['modal'] === '0' ||
       strtolower($atts['modal']) === 'no'
   ) ? 'false' : 'true';

   ob_start();
   ?>

<!-- Caja de chat -->
<style>

/* ==== Pantalla de Carga ==== */
.loading-screen {
  max-width: 420px;
  margin: 0 auto;
  padding: 32px 24px;
  text-align: center;
  font-family: system-ui, -apple-system, BlinkMacSystemFont, sans-serif;
  color: #0b2b4b;
}

.loading-logo {
  text-align: center;
  margin-bottom: 24px;
}

.loading-logo img {
  width: 170px;
  height: auto;
  display: inline-block;
}

.loading-title {
  font-size: 36px;
  margin-bottom: 8px;
}

.loading-subtitle {
  font-size: 22px;
  color: #1b6fb8;
  margin-bottom: 16px;
}

.loading-text {
  font-size: 16px;
  color: #4a5f73;
  margin-bottom: 28px;
}

.loading-benefits {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 14px;
  margin-bottom: 28px;
}

.benefit-card {
  background: #eef5f9;
  border-radius: 14px;
  padding: 16px 10px;
  font-size: 14px;
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.benefit-card .icon {
  font-size: 22px;
  opacity: 1 !important;
  
}
  .loading-screen img {
    opacity: 1 !important;
  }

.loading-start-button {
  width: 100%;
  padding: 16px;
  border-radius: 999px;
  border: none;
  background: linear-gradient(180deg, #1b6fb8, #0b4f8a);
  color: white;
  font-size: 18px;
  font-weight: 600;
  cursor: pointer;
  margin-bottom: 18px;
}

.loading-start-button:hover {
  opacity: 0.95;
}

.loading-privacy {
  font-size: 13px;
  color: #7a8b9a;
}

/* ==== Logo fijo UNITEC en desktop, sobre el coach-container ==== */
.coach-unitec-logo {
  position: fixed;
  top: 16px;
  left: 50%;
  transform: translateX(-50%);
  z-index: 10000;
  display: none; /* se mostrará solo después de validar matrícula en desktop */
  pointer-events: none;
}

.coach-unitec-logo img {
  height: 60px;
  width:100px;
  object-fit: contain;
}

/* Ajuste específico para mobile: altura mínima alta como en el diseño */
@media screen and (max-width: 480px) {
  .loading-screen {
   display: block;
     min-height: 100dvh;
    padding: 14px 16px 20px;
    justify-content: center;
    align-items: center;
    align-self: stretch;
    position: relative;
    z-index: 99998 !important;
  }
.loading-logo {
  width: 120px;
  height: auto;
  
}
}

.recurso-btn {
  display: inline-block;
  padding: 12px 20px;
  margin-top: 10px;
  margin-bottom: 10px;
  width: 100%;
  background: #35688B;
  color: white;
  font-family: "Public Sans", sans-serif;
  font-size: 15px;
  font-weight: 600;
  border-radius: 12px;
  text-align: center;
  text-decoration: none;
  cursor: pointer;
  box-shadow: 0px 2px 4px rgba(0,0,0,0.15);
}

html, body {
  height: 100%;
  margin: 0;
  font-family: "Public Sans", sans-serif;
  color: #1c1e31ff;
}

html, body, .elementor, .elementor-section, .elementor-container, .elementor-widget-wrap {
  color: #1c1e31ff !important;
}

#coach-container {
  display: none;
  flex-direction: column;
  height: 100vh;
  max-height:100vh;     
  background: #ffffff;
  overflow: hidden;
  
}

#chat-log {
  padding: 16px;
  flex: 1;
  display: flex;
  flex-direction: column;
  gap: 16px;
  overflow-y: auto;
  padding-bottom: 240px;
}
#chat-log,
.chat-input {
  width: 100%;
  max-width: 800px;   
  margin: 0 auto;

}
#chat-log::-webkit-scrollbar {
  width: 6px;              /* 👈 achica el grosor */
}

#chat-log::-webkit-scrollbar-track {
  background: transparent; /* fondo */
}

#chat-log::-webkit-scrollbar-thumb {
   background-color: transparent;   /* 👈 invisible */
  border-radius: 999px;
  transition: background-color 0.2s ease;
}

#chat-log::-webkit-scrollbar-thumb:hover {
  background-color: rgba(0,0,0,0.4);
}


 .mensaje-coach {
  background: #E6F4F3;                 
  padding: 16px 18px;
  border-radius: 18px 18px 18px 6px;   
  max-width: 85%;
  align-self: flex-start;

  font-size: 16px;
  line-height: 1.5;
  color: #0A3F63;

  word-break: break-word;
}

.mensaje-coach a {
  color: #35688B !important;
  text-decoration: underline !important;
}

.mensaje-coach a:hover {
  color: #35688B !important;
  text-decoration: underline;
}

.mensaje-usuario {
  background: #0A3F63;
  color: #ffffff;

  padding: 14px 18px;
  border-radius: 18px 18px 6px 18px;
  max-width: 80%;
  align-self: flex-end;

  font-size: 16px;
  line-height: 1.5;
}

.mensaje-usuario p {
  margin: 0;
}

.chat-input{
  position:fixed;
  left:50%;
  transform:translateX(-50%);
  bottom:24px;
  z-index:9999;
  max-width: 100%;
  width: min(900px, 100%);
  display:flex;
  gap:12px;

  padding:14px 16px;
  padding-bottom: calc(14px + env(safe-area-inset-bottom));

  background:#fff;
  border-top:1px solid #E6EEF4;
  
}
.chat-input::after {
  content: "";
  position: absolute;
  left: 0;
  bottom: -120px;     /* 👈 se extiende hacia ABAJO */
  width: 100%;
  height: 120px;      /* 👈 cuanto tapa */
  background: #fff;   /* 👈 blanco sólido */
  pointer-events: none;
}

.chat-input input {
  flex: 1;
  padding: 14px 16px;
  font-size: 16px;

  border: 1px solid #D6E2EC;
  border-radius: 24px;
 word-break: break-word;
  outline: none;
}

.chat-input input::placeholder {
  color: #000;
}

.chat-input button {
  width: 48px;
  height: 48px;

  border-radius: 50%;
  background: #9BB9D3;
  border: none;

  display: flex;
  align-items: center;
  justify-content: center;
}

.chat-input button:hover {
  background-color: #1E1E1E;
}

em {
  color: #aaa;
  font-style: italic;
}

ul, li, p, strong {
  color: #1c1e31ff;
}

a {
  color: #3E57FF;
  text-decoration: underline;
}

a:hover {
  color: #2c3bd1;
  text-decoration: underline;
}

.mensaje-usuario p {
  color: white;
}

#chat-toggle-button,
#chat-close-button {
  display: none;
}

@keyframes bounce {
  0%, 100% {
    transform: translateY(0);
  }
  20% {
    transform: translateY(-10px);
  }
  40% {
    transform: translateY(0);
  }
  60% {
    transform: translateY(-6px);
  }
  80% {
    transform: translateY(0);
  }
}

#chat-toggle-button.rebote {
  animation: bounce 1s ease;
  animation-iteration-count: 3;
}

.opciones-container {
  display: flex;
  flex-wrap: wrap;
  gap: 6px; /* espacio entre botones */
  margin-top: 10px;
}

.opcion-btn {
  color: #000;
  font-weight: 400;
  border: 2px solid #E6E6E6;
  border-radius: 8px;
  padding: 8px 12px;
  background-color: #F5F5F5;
  transition: transform 0.15s ease, box-shadow 0.15s ease, background-color 0.15s ease;
  cursor: pointer;
  text-align: left;
  font-size: 12px;
}

.opcion-btn:hover {
  transform: translateY(-1px);
  box-shadow: 0 4px 10px rgba(0,0,0,0.12);
}

/* <<< ESTADO SELECCIONADO >>> */
.opcion-btn.selected {
  background-color: #F5F5F5;
  border-color: #35688B;
}



/* 🔽 SOLO MOBILE 🔽 */
@media screen and (max-width: 480px) {
  html, body {
    height: auto;
    min-height: 100%;
  }

  /* Modo modal en mobile */
  #coach-container.coach-modal-mobile {
    position: fixed;
    top: 0;
    left: 0;
    height: auto;
    max-height: 100dvh;
    min-height: 100dvh;
    width: 100%;
    background: white;
    z-index: 9999;
    display: none;
    flex-direction: column;
    padding: 10px 0 0 0;
    overflow-y: hidden;
  }

  /* Modo inline en mobile (sin modal) */
  #coach-container.coach-inline-mobile {
  position: fixed;
  top: 0;
  left: 0;
  width: 100%;
  height: 100dvh;
  max-height: 100dvh;
  min-height: 100dvh;
  background: white;
  z-index: 9998;
  display: flex;
  flex-direction: column;
  padding: 0;
  overflow-y: hidden;
  box-sizing: border-box;
}

  /* Ocultar botones flotantes cuando NO usamos modal en mobile */
  #coach-container.coach-inline-mobile ~ #chat-toggle-button,
  #coach-container.coach-inline-mobile ~ #chat-close-button {
    display: none !important;
  }


  .mensaje-coach,
  .mensaje-usuario {
    font-size: 14px;
    font-family: "Public Sans", sans-serif; 
    max-width: 95%;
  }
.chat-input{
  position: fixed;
  left: 50%;
  transform: translateX(-50%);
  bottom: 20px;               /* 👈 lo sube */
  z-index: 9999;

  width: min(800px, 100%);
  box-sizing: border-box;
  display:flex;
  gap:12px;

  padding:14px 16px;
  padding-bottom: calc(14px + env(safe-area-inset-bottom));

  background:#fff;
  border-top:1px solid #E6EEF4;
}

  .chat-input input {
    font-size: 16px;
    font-family: "Public Sans", sans-serif; 
    padding: 10px;
  }

  .chat-input button {
    font-size: 13px;
    font-family: "Public Sans", sans-serif; 
    padding: 0;
    width: 40px;
    height: 40px;
    display: flex;
    align-items: center;
    justify-content: center;
  }

  #chat-toggle-button {
    display: none !important;
    position: fixed;
    bottom: 20px;
    right: 20px;
    width: 56px;
    height: 56px;
    background-color: #3E57FF;
    border-radius: 50%;
    justify-content: center;
    align-items: center;
    color: white;
    font-size: 24px;
    z-index: 9998;
    box-shadow: 0 4px 12px rgba(0, 0, 0, 0.3);
    cursor: pointer;
  }

  #chat-close-button {
    display: none;
    position: fixed;
    top: 10px;
    right: 10px;
    font-size: 28px;
    font-weight: bold;
    color: #888;
    z-index: 10001;
    cursor: pointer;
    background-color: white;
    border-radius: 50%;
    width: 40px;
    height: 40px;
    text-align: center;
    line-height: 40px;
    box-shadow: 0 2px 6px rgba(0,0,0,0.2);
  }



.screening-footer {
  padding: 10px 16px 16px 16px;
}

.screening-footer-inner {
  max-width: none;
}
  #chat-log {
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    justify-content: flex-start;
  }

  .typing-indicator {
    position: static;
    background: #E6F4F3;
    margin-left: 16px !important; 
    padding: 14px 18px !important ;
    border-radius: 18px 18px 18px 6px;
    max-width: 85%;
  }

}

.matricula-screen {
  width: 100%;
  min-height: 100vh;
  background: #ffffff;
  display: flex;
  flex-direction: column;
  font-family: 'Public Sans', sans-serif;
}

/* Header */
.matricula-header {
  height: 72px;
  background: linear-gradient(90deg, #0E5A8A, #0A3F63);
  color: #ffffff;
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 0 16px;
}

.header-left {
  display: flex;
  align-items: center;
  gap: 12px;
}

.header-logo {
  width: 40px;
  height: 40px;
  border-radius: 50%;
}

.header-title {
  font-size: 16px;
  font-weight: 600;
}

.header-subtitle {
  font-size: 13px;
  opacity: 0.9;
}

.status-dot {
  width: 10px;
  height: 10px;
  background: #2ECC71;
  border-radius: 50%;
}

/* Contenido */
.matricula-content {
  flex: 1;
  padding: 40px 24px;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 20px;
  text-align: center;
}

.matricula-title {
  font-size: 18px;
  color: #0A3F63;
  max-width: 320px;
}

.matricula-input {
  width: 100%;
  max-width: 320px;
  padding: 14px 16px;
  border-radius: 16px;
  border: 2px solid #E6EEF4;
  font-size: 16px;
  text-align: center;
}

.matricula-input:focus {
  outline: none;
  border-color: #0E5A8A;
}

.matricula-button {
  width: 100%;
  max-width: 320px;
  height: 48px;
  border-radius: 16px;
  border: none;
  background: #9BB9D3;
  color: #ffffff;
  font-size: 16px;
  font-weight: 600;
  cursor: pointer;
}

.matricula-button:hover {
  background: #7FA4C4;
}

.app-container {
  max-width: 420px;
  margin: 0 auto;
  width: 100%;
  display: flex;
  flex-direction: column;
  flex: 1;             
}
.typing-indicator {
  display: flex;
  position: absolute;
  bottom: 160px; 
  gap: 6px;
  padding: 16px;
  margin-top: 5px;
  margin-right: 180px;
margin-left: 180px;
  width: fit-content;
  background:  #E6F4F3;
  border-radius: 14px;

}

.typing-indicator span {
  width: 8px;
  height: 8px;
  background: #cedbda;
  border-radius: 50%;
  animation: typing 1.4s infinite ease-in-out;
}

.typing-indicator span:nth-child(1) {
  animation-delay: 0s;
}
.typing-indicator span:nth-child(2) {
  animation-delay: 0.2s;
}
.typing-indicator span:nth-child(3) {
  animation-delay: 0.4s;
}

@keyframes typing {
  0% { opacity: 0.3; }
  50% { opacity: 1; }
  100% { opacity: 0.3; }
}

.hidden {
  display: none;
}
.mensaje.typing-indicator {
  width: fit-content;
}
.chips-container {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  margin-top: 10px;
}

.chip {
  padding: 8px 14px;
  border-radius: 999px;
  border: 1px solid #cfd8e3;
  background: #f6f8fb;
  font-size: 13px;
  cursor: pointer;
  transition: all .2s ease;
}

.chip:hover {
  background: #e8f0ff;
  border-color: #4f7cff;
}

.chip.selected {
  background: #4f7cff;
  color: #fff;
  border-color: #4f7cff;
}
.matricula-error {
  color: #D93025; /* rojo accesible */
  font-size: 14px;
  margin-top: 12px;
  text-align: center;
  font-weight: 500;
  transition: opacity 0.3s ease;
}

.matricula-error.hidden {
  opacity: 0;
  pointer-events: none;
}

</style>

<script>
  // Flag global para controlar el modo modal en mobile
  const AGENTE_MODAL_MOBILE = <?php echo $modal_flag; ?>;
</script>
<script>
  const AJAX_URL = "<?php echo admin_url('admin-ajax.php'); ?>";
</script>
<link
  rel="preload"
  href="https://staging2.geroeducacion.com/wp-content/uploads/2025/05/UNITEC_Logo.jpg"
  as="image"
/ >
<link
  rel="preload"
  href="https://staging2.geroeducacion.com/wp-content/uploads/2025/11/Vector.png"
  as="image"
/ >

<div id="loading-screen" class="loading-screen">
<div class="loading-logo">
  <img
    src="https://staging2.geroeducacion.com/wp-content/uploads/2025/05/UNITEC_Logo.jpg"
    alt="UNITEC"
  />
</div>

  <h1 class="loading-title">
    ¡Hola! <span class="wave">👋</span>
  </h1>

  <h2 class="loading-subtitle">
    Soy tu Asistente UNITEC
  </h2>

  <p class="loading-text">
    Estoy aquí para acompañarte en tu camino universitario.
    Cuéntame cómo te sientes o qué te preocupa, sin presión.
  </p>

  <div class="loading-benefits">
    <div class="benefit-card">
      <span class="icon">💬</span>
      <span>Conversación<br>confidencial</span>
    </div>

    <div class="benefit-card">
      <span class="icon">🎯</span>
      <span>Orientación<br>personalizada</span>
    </div>

    <div class="benefit-card">
      <span class="icon">📚</span>
      <span>Recursos<br>de apoyo</span>
    </div>

    <div class="benefit-card">
      <span class="icon">❤️</span>
      <span>Acompañamiento<br>real</span>
    </div>
  </div>

  <button id="start-chat" class="loading-start-button">
    Comenzar conversación
  </button>

  <p class="loading-privacy">
    Tu privacidad es importante. Esta conversación es confidencial.
  </p>

</div>

<div id="coach-container" class="<?php echo ($modal_flag === 'true' ? 'coach-modal-mobile' : 'coach-inline-mobile'); ?>">
  <div id="chat-log" class="chat-log"></div>
<div id="typing-indicator" class=" typing-indicator hidden">
  <span></span><span></span><span></span>
</div>
  <div class="chat-input">
    <input type="text" id="user-input" placeholder="Escribe tu mensaje..."  aria-label="Mensaje para el coach">
    <button onclick="enviarMensaje()"><i class="fas fa-paper-plane"></i></button>
  </div>
</div>

<div id="chat-toggle-button">
  <i class="fas fa-comments"></i>
</div>

<div id="chat-close-button">×</div>

<script>
const link = document.createElement('link');
link.rel = 'stylesheet';
link.href = 'https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css';
link.crossOrigin = 'anonymous';
document.head.appendChild(link);

const markedScript = document.createElement('script');
markedScript.src = 'https://cdn.jsdelivr.net/npm/marked/marked.min.js';
markedScript.defer = true;
document.head.appendChild(markedScript);

const modelo = "gpt-4o";
const IS_MOBILE = window.matchMedia && window.matchMedia("(max-width: 480px)").matches;
const AGENTE_MODAL = (typeof AGENTE_MODAL_MOBILE !== "undefined") ? AGENTE_MODAL_MOBILE : true;

// ====== Estado global ======
let USER_ID = 0;
let MATRICULA = "";
let NOMBRE_ESTUDIANTE = "";
let CARRERA_ESTUDIANTE = "";
let RIASEC_CARRERA_ESTUDIANTE = "";
cliente_nombre = "UNITEC";
let mensajes = [];
let historialPlano = "";
let usuarioIntervino = false;
let inicializando = true;
let esperandoMatricula = true;
let inactividadTimeoutId = null;
const MINUTOS_INACTIVIDAD_CLASIFICACION = 5; // podés cambiarlo si querés

 /// Utilidades para habilitar / deshabilitar input
function setInputEnabled(enabled) {
  const input = document.getElementById("user-input");
  const btn = document.querySelector(".chat-input button");
  if (input) input.disabled = !enabled;
  if (btn) btn.disabled = !enabled;
}

// ====== Guardar conversación ======
function guardarConversacion() {
  if (!USER_ID || USER_ID <= 0) return;
  if (!usuarioIntervino) return;
  if (historialPlano.trim().length < 1) return;

  const payload = { id: USER_ID, conversacion: historialPlano.trim() };

  fetch("/wp-json/gero/v1/guardar-conversacion-agente", {
    method: "POST",
    body: JSON.stringify(payload),
    headers: { "Content-Type": "application/json" },
    keepalive: true
  })
  .then(r => r.json().then(j => {
    if (!r.ok) {
      console.warn("❌ Error al guardar:", r.status, j);
    }
  }))
  .catch(err => console.error("❌ Error de red al guardar:", err));
}

// === Helper para transformar URLs en botones CTA ===
function transformarCTA(text) {
  // Ya no transformamos los links en botones.
  // Dejamos el texto tal cual lo envía el agente,
  // incluyendo etiquetas <a href="..." target="_blank"> si vienen en el mensaje.
  return text;
}

// ====== Render de mensajes ======
function agregarMensaje(remitente, texto, { autoScroll = true, addToHist = true } = {}) {
  const chatLog = document.getElementById("chat-log");
  if (!chatLog) return;

  let textoProcesado = texto;
  if (remitente !== "usuario") {
    textoProcesado = transformarCTA(textoProcesado);
  }

  const textoConSaltos = textoProcesado.replace(/\n/g, "<br>");
  const textoFormateado = formatearTextoConListas(textoConSaltos);

  const mensaje = document.createElement("div");
  mensaje.className = remitente === "usuario" ? "mensaje-usuario" : "mensaje-coach";
  mensaje.innerHTML = textoFormateado;
  chatLog.appendChild(mensaje);
  requestAnimationFrame(scrollChatToBottom);

  mensaje.querySelectorAll("a").forEach(link => {
    link.target = "_blank";
    link.rel = "noopener noreferrer";
  });

  if (addToHist) {
    const limpio = texto.replace(/<[^>]+>/g, "").trim();
    historialPlano += `${remitente === "usuario" ? "Usuario" : "Agente"}: ${limpio}\n\n`;

    if (remitente === "usuario") {
      usuarioIntervino = true;
    }
    guardarConversacion();
  }

  if (autoScroll && !inicializando) {
  requestAnimationFrame(() => {
    updateChatInputHeight();
    chatLog.scrollTop = chatLog.scrollHeight;
  });

}
}
function formatearTextoConListas(texto) {
  if (typeof marked !== "undefined" && marked.parse) {
    return marked.parse(texto);
  }
  return texto;
}

// Helper: detectar mobile
function esMobileDevice() {
  return window.matchMedia && window.matchMedia("(max-width: 480px)").matches;
}

// Helper: mostrar / ocultar el input global del chat
function toggleChatInput(visible) {
  const chatInputBar = document.querySelector(".chat-input");
  if (!chatInputBar) return;

  chatInputBar.style.display = visible ? "flex" : "none";

  // Cuando volvemos a mostrar el input (fin del screening), ocultamos el footer del screening
  if (visible) {
    const footer = document.getElementById("screening-footer");
    const footerInner = document.getElementById("screening-footer-inner");
    if (footer) {
      footer.style.display = "none";
    }
    if (footerInner) {
      footerInner.innerHTML = "";
    }
  }
}

// Helper: remover la tarjeta inicial de matrícula en mobile
function removeMatriculaCard() {
    const card = document.getElementById("matricula-card-mobile");
    if (card && card.parentNode) {
      card.parentNode.removeChild(card);
    }
    document.body.style.overflow = ""; // vuelve a habilitar el scroll
}



// ====== Paso 1: Pedir matrícula al cargar ======
document.addEventListener("DOMContentLoaded", function () {
  const chatLog = document.getElementById("chat-log");
  if (!chatLog) return;

  // Iniciamos el observer que mueve el botón "Siguiente" al footer fijo
  //screeningFooterObserver.observe(chatLog, { childList: true, subtree: true });

  // Ocultamos el input global del chat en TODOS los dispositivos
  toggleChatInput(false);

  const cardWrapper = document.createElement("div");
  cardWrapper.id = "matricula-card-mobile"; // se reutiliza el mismo id
  cardWrapper.innerHTML = `
<div id="matricula-screen" class="matricula-screen">
<div class="app-container">
  <!-- Header -->
  <div class="matricula-header">
    <div class="header-left">
      <div class="header-text">
        <div class="header-title">Asistente UNITEC</div>
        <div class="header-subtitle">Aquí para acompañarte</div>
      </div>
    </div>

    <div class="header-status">
      <span class="status-dot"></span>
    </div>
  </div>

  <!-- Contenido -->
  <div class="matricula-content">
    <p class="matricula-title">
      Para brindarte una mejor atención, ingresa tu matrícula:
    </p>

    <input
      type="text"
      id="matricula-input-mobile"
      class="matricula-input"
      placeholder="Ej: 12345678"
      autocomplete="off"
    />

    <button
      id="matricula-submit-mobile"
      class="matricula-button"
      type="button"
    >
      Continuar
    </button>
    <div id="matricula-error" class="matricula-error hidden">
  La matrícula ingresada no es válida
</div>
  </div>

</div>
</div>`;

  chatLog.appendChild(cardWrapper);
  document.body.style.overflow = "hidden";
  
  chatLog.scrollTop = chatLog.scrollHeight;

  const inputMatricula = cardWrapper.querySelector("#matricula-input-mobile");
  const btnMatricula = cardWrapper.querySelector("#matricula-submit-mobile");

  if (inputMatricula) {
    inputMatricula.focus();
  }

  function enviarMatriculaDesdeTarjeta() {
    if (!inputMatricula) return;
    const valor = (inputMatricula.value || "").trim();
    if (!valor) {
      inputMatricula.focus();
      return;
    }
    // Llamamos al mismo flujo de validación que antes
    manejarMatricula(valor);
  }

  if (btnMatricula) {
    btnMatricula.addEventListener("click", enviarMatriculaDesdeTarjeta);
  }

 if (inputMatricula) {
    inputMatricula.addEventListener("keydown", function (e) {
      if (e.key === "Enter") {
        e.preventDefault();
        enviarMatriculaDesdeTarjeta();
      }
    });
  }

  // Ajustes extra para el modo inline en mobile (sin modal)
  if (IS_MOBILE && !AGENTE_MODAL) {
    const coachContainer = document.getElementById("coach-container");
    const toggleBtn = document.getElementById("chat-toggle-button");
    const closeBtn = document.getElementById("chat-close-button");

    if (coachContainer) {
      coachContainer.style.display = "flex";
      coachContainer.style.position = "relative";
      coachContainer.style.maxHeight = "none";
      coachContainer.style.minHeight = "0";
      coachContainer.style.zIndex = "auto";
      coachContainer.style.overflowY = "visible";
    }
    if (toggleBtn) toggleBtn.style.display = "none";
    if (closeBtn) closeBtn.style.display = "none";
  }
});

// Mostrar pantalla de carga: esperar a que las imágenes estén listas y luego mantener 3 segundos
document.addEventListener("DOMContentLoaded", function () {

  const startBtn = document.querySelector(".loading-start-button");

  if (!startBtn) {
    console.error("No existe el botón de inicio");
    return;
  }

  startBtn.addEventListener("click", function () {

    const loading = document.getElementById("loading-screen");
    const coach   = document.getElementById("coach-container");

    if (loading) {
      loading.remove(); 
    }

    if (coach) {
      coach.style.display = "block";
    }

    window.loadingCompleted = true;
  });

});

function mostrarErrorMatriculaTemporal() {
  const errorEl = document.getElementById("matricula-error");
  if (!errorEl) return;

  // Mostrar
  errorEl.classList.remove("hidden");

  // Ocultar después de 3 segundos
  setTimeout(() => {
    errorEl.classList.add("hidden");
  }, 3000);
}
async function pedirSaludoInicial() {
  try {
    
    const res = await fetch("/wp-json/gero/v1/chat-openai-agente", {
      method: "POST",
      headers: {
        "Content-Type": "application/json"
      },
      body: JSON.stringify({
        messages: [
          {
            role: "system",
            content: `Generá un saludo inicial breve, cálido y humano para un estudiante universitario llamado ${NOMBRE_ESTUDIANTE} que muestra señales de desorientación académica. Preséntate de forma natural como su asistente de UNITEC, sin tono institucional ni promocional. Usá su nombre de manera cercana. El mensaje debe incluir exactamente una pregunta abierta y simple para iniciar la conversación, orientada a entender qué es lo que más le genera dudas hoy sobre su elección de carrera. No listes opciones, no enumeres, no hagas preguntas complejas.`
          }
        ],
        modo: "charla"
      })
    });

    const data = await res.json();

    const saludo =
  data?.choices?.[0]?.message?.content ??
  "Hola 🙂 ¿Cómo te puedo ayudar hoy?";
 ocultarTyping();
agregarMensaje("coach", saludo);
  } catch (e) {
    console.error("Error generando saludo inicial:", e);
    agregarMensaje("coach", "Hola 🙂 ¿Cómo te puedo ayudar hoy?");
  }
}

// ====== Manejo de matrícula ======
async function manejarMatricula(matricula) {
  MATRICULA = matricula;

  // En desktop, reflejamos la matrícula como mensaje del usuario en el chat.
  // En mobile, la matrícula ya está en la tarjeta, así que no generamos burbuja adicional.
  
  setInputEnabled(false);

  try {
    // Validar matrícula en tu backend
    const res = await fetch(`/wp-json/gero/v1/validar-matricula?matricula=${encodeURIComponent(matricula)}`);
    const data = await res.json();

if (!res.ok || !data?.success) {
  mostrarErrorMatriculaTemporal();
  setInputEnabled(true);
  return;
}

    // Ajustá esta parte según lo que devuelva tu endpoint
    USER_ID = data.user_id || 0;
    TIENE_REGISTRO_AGENTE = !!data.tiene_registro_agente;


    if (!USER_ID) {
      agregarMensaje("coach", "No pudimos vincular tu matrícula con un usuario. Avisá a tu institución, por favor.");
      setInputEnabled(true);
      return;
    }

    // Si existe la tarjeta de matrícula (mobile o desktop), la removemos
    removeMatriculaCard();
   
    

    // Mostrar logo fijo de UNITEC solo en desktop después de validar matrícula
    //if (!IS_MOBILE) {
      const unitecLogo = document.getElementById("coach-unitec-logo");
      if (unitecLogo) {
        unitecLogo.style.display = "block";
      }
    //}

    // Si estamos en mobile y el shortcode está configurado sin modal,
    // mostramos directamente el coach-container en la pantalla.
    if (IS_MOBILE && !AGENTE_MODAL) {
      const coachContainer = document.getElementById("coach-container");
      if (coachContainer) {
        coachContainer.style.display = "block";
      }
    }

    // Si NO existe un registro en byw_agente_retencion para esta matrícula, hacemos primero el screening previo
    if (!TIENE_REGISTRO_AGENTE) {
    toggleChatInput(true);
    await cargarDatosUsuarioYHistorial();
    esperandoMatricula = false;
     if (!window.saludoInicialEnviado) {
      window.saludoInicialEnviado = true;
      mostrarTyping();
      await pedirSaludoInicial();
    }

      toggleChatInput(true);
      setInputEnabled(true);
      const coach = document.getElementById("coach-container");

      if (coach) {
        coach.style.display = "flex"; // 👈 aseguramos layout flex
      }

      requestAnimationFrame(() => {
        requestAnimationFrame(() => {
          scrollChatToBottom();
        });
      });
      return;
    }
    // Si ya existe registro (aunque la lista esté vacía), avanzamos directo al agente
    toggleChatInput(true);
    await cargarDatosUsuarioYHistorial();
    esperandoMatricula = false;
    setInputEnabled(true);
    esperandoMatricula = false;
    setInputEnabled(true);
  } catch (e) {
    console.error("Error validando matrícula:", e);
    agregarMensaje("coach", "Tuvimos un problema validando tu matrícula. Probá de nuevo, por favor.");
    setInputEnabled(true);
  }
}


// ====== Paso 2: Cargar datos de usuario + historial simple ======
async function cargarDatosUsuarioYHistorial() {
  try {
    const inputInicial = document.getElementById("user-input");
    inputInicial && inputInicial.blur();

    // 1️⃣ Traer datos del estudiante
    const response = await fetch(`/wp-json/gero/v1/usuarios-habilitados?id=${USER_ID}`);
    const data = await response.json();
    NOMBRE_ESTUDIANTE = data?.nombre || "";

    if (!response.ok || data.error) {
      agregarMensaje(
        "coach",
        "No pudimos cargar tus datos. Avisá a tu institución, por favor."
      );
      return;
    }

    const { nombre, carrera, riasec } = data;


    // Guardar datos globales
    CARRERA_ESTUDIANTE = carrera || "";
    RIASEC_CARRERA_ESTUDIANTE = riasec || "";
    
    console.log(" carrera:", CARRERA_ESTUDIANTE);
    console.log("RIASEC carrera:", RIASEC_CARRERA_ESTUDIANTE);

    // 2️⃣ Traer system prompt
    const promptRes = await fetch("/wp-json/gero/v1/system-prompt-agente");
    const promptData = await promptRes.json();

    // 3️⃣ Reemplazar variables
function reemplazarVariables(template, variables) {
  return template.replace(/{(.*?)}/g, (_, key) => variables[key.trim()] || "");
}

   const variables = {
    cliente_nombre,
  CARRERA_ESTUDIANTE,
  RIASEC_CARRERA_ESTUDIANTE,
};

    const systemPrompt = reemplazarVariables(promptData.prompt, variables);

    // 4️⃣ Inicializar mensajes SOLO con system
    mensajes = [
      { role: "system", content: systemPrompt }
    ];

  } catch (err) {
    console.error("Error cargando datos del usuario:", err);
    agregarMensaje(
      "coach",
      "No pudimos cargar tus datos. Intentá recargar la página."
    );
  } finally {
    inicializando = false;
  }
}

function activarSeleccionMultiple(containerSelector, callback) {
  const container = document.querySelector(containerSelector);
  if (!container) return;

  container.querySelectorAll(".opcion-btn").forEach(btn => {
    btn.addEventListener("click", () => {
      btn.classList.toggle("selected"); // activa o desactiva

      // recopilamos los valores seleccionados
      const seleccionados = Array.from(
        container.querySelectorAll(".opcion-btn.selected")
      ).map(b => b.dataset.value);

      callback(seleccionados);
    });
  });
}


// ====== Envío de mensajes ======
async function enviarMensaje() {
  const input = document.getElementById("user-input");
  if (!input) return;

  const texto = input.value.trim();
  if (!texto) return;

  // Si todavía estamos esperando matrícula, manejamos este mensaje como matrícula
  if (esperandoMatricula) {
    input.value = "";
    await manejarMatricula(texto);
    return;
  }

  // A partir de acá, flujo normal de chat con el modelo
  agregarMensaje("usuario", texto);
  mensajes.push({
  role: "system",
  content: "Respondé como en una charla humana. No uses listas, viñetas ni numeraciones. No enumeres cosas para hacer. Hablá en párrafos. Máximo 75 palabras"
});
  mensajes.push({ role: "user", content: texto });
  input.value = "";

  mostrarTyping();

  fetch("/wp-json/gero/v1/chat-openai-agente", {
    method: "POST",
    headers: { "Content-Type": "application/json" },
    body: JSON.stringify({ messages: mensajes })
  })
    .then(res => res.json())
    .then(data => {
      ocultarTyping();

      if (data.choices && data.choices.length > 0) {
        const respuesta = data.choices[0].message.content;
        agregarMensaje("coach", respuesta);
        mensajes.push({ role: "assistant", content: respuesta });
      } else {
        agregarMensaje("coach", "No entendí tu mensaje. ¿Querés intentar de nuevo?");
      }
    })
    .catch(err => {
      console.error("Error:", err);
      const typing = document.getElementById("typing");
      if (typing) typing.remove();
      agregarMensaje("coach", "Ups... hubo un problema al responder. Probá de nuevo más tarde.");
    });
}

// Enviar con Enter
document.addEventListener("DOMContentLoaded", function () {
  const input = document.getElementById("user-input");
  if (input) {
    input.addEventListener("keypress", function (e) {
      if (e.key === "Enter") {
        e.preventDefault();
        enviarMensaje();
      }
    });
  }
});

// ====== Modal en mobile ======
document.addEventListener("DOMContentLoaded", function () {
  const isMobile = window.matchMedia("(max-width: 480px)").matches;

  if (isMobile) {
    const toggleBtn = document.getElementById("chat-toggle-button");
    const closeBtn = document.getElementById("chat-close-button");
    const chatContainer = document.getElementById("coach-container");

    toggleBtn.classList.add("rebote");

    function ajustarAlturaChat() {
      chatContainer.style.maxHeight = window.innerHeight + "px";
    }

    ajustarAlturaChat();
    window.addEventListener("resize", ajustarAlturaChat);

    toggleBtn.addEventListener("click", () => {
      chatContainer.style.display = "flex";
      toggleBtn.style.display = "none";
      closeBtn.style.display = "block";
      document.body.style.overflow = "hidden";

      const chatLog = document.getElementById("chat-log");
      setTimeout(() => { chatLog.scrollTop = chatLog.scrollHeight; }, 100);
    });

    closeBtn.addEventListener("click", () => {
      chatContainer.style.display = "none";
      toggleBtn.style.display = "flex";
      closeBtn.style.display = "none";
      document.body.style.overflow = "";
    });

    const input = document.getElementById("user-input");
    input.addEventListener("focus", () => {
      setTimeout(() => {
        const chatLog = document.getElementById("chat-log");
        chatLog.scrollTop = chatLog.scrollHeight;
      }, 300);
    });
  }
});

function updateChatInputHeight() {
  const inputBar = document.querySelector(".chat-input");
  if (!inputBar) return;
  const h = inputBar.getBoundingClientRect().height;
  document.documentElement.style.setProperty("--chat-input-h", `${Math.ceil(h)}px`);
}

function scrollChatToBottom(force = true) {
  const chatLog = document.getElementById("chat-log");
  if (!chatLog) return;

  const OFFSET = 300; // 👈 AJUSTÁ ESTE VALOR (80–160)

  requestAnimationFrame(() => {
    chatLog.scrollTop = chatLog.scrollHeight - OFFSET;
  });
}

function mostrarTyping() {
  const typing = document.getElementById("typing-indicator");
  if (!typing) return;

  typing.classList.remove("hidden");

  // 🔧 forzar repaint
  typing.getBoundingClientRect();

  scrollChatToBottom();
}
function ocultarTyping() {
  const typing = document.getElementById("typing-indicator");
  if (!typing) return;

  typing.classList.add("hidden");
  scrollChatToBottom(true);
}
</script>
<?php
   return ob_get_clean();
});
