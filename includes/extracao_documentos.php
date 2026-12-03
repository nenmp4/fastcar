<?php
/**
 * Extração por IA dos documentos que o cliente sobe sozinho no wizard
 * público (public/documentos.php): CNH, comprovante de endereço, contrato
 * de financiamento. Pedido do José/Jean em 13/09/2026: em vez do cliente
 * digitar nome/CPF/endereço à mão (e poder errar sem ninguém perceber até
 * o contrato já estar pronto), a IA lê a foto/PDF de cada documento assim
 * que ele sobe e PRÉ-PREENCHE os campos — o cliente só revisa/corrige e
 * confirma, um documento por vez, antes de avançar pro próximo. Mesmo
 * mecanismo (Gemini multimodal, `inlineData` com o mime real, PDF incluso
 * sem precisar de biblioteca de OCR — já validado em produção no
 * JurídicoSaaS, api/financeiro-ler-comprovante.php) que já processa
 * áudio/imagem do WhatsApp aqui (includes/gemini.php::geminiCallComMidia()).
 *
 * Preenchimento é sempre "fill-if-empty" (nunca sobrescreve dado que já
 * existia — mesmo padrão de includes/ia_qualificacao.php) e a IA nunca
 * inventa: campo não legível na imagem volta como string vazia (regra #3
 * do CLAUDE.md). Sem chave Gemini configurada — único provedor multimodal
 * neste projeto, sem fallback OpenAI pra isso, mesma limitação já existente
 * pro áudio/imagem do WhatsApp — a extração simplesmente não roda; o
 * cliente digita manualmente na tela de revisão, sem travar o wizard.
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/documentos.php';
require_once __DIR__ . '/gemini.php';
require_once __DIR__ . '/openai.php';
require_once __DIR__ . '/extracao_local.php';

/**
 * 1 prompt por tipo de documento — pede só os campos que fazem sentido
 * extrair daquele documento específico, sempre em JSON.
 */
const EXTRACAO_DOCUMENTO_CAMPOS = [
    'cnh'                    => ['nome', 'cpf', 'rg', 'cnh'],
    'comprovante_endereco'   => ['endereco'],
    'contrato_financiamento' => [
        'banco_financiamento', 'veiculo_marca', 'veiculo_modelo', 'veiculo_ano',
        'veiculo_placa', 'veiculo_renavam', 'veiculo_chassi',
        'valor_parcela', 'parcelas_restantes', 'contrato_financiamento_numero',
    ],
    'crlv' => ['veiculo_marca', 'veiculo_modelo', 'veiculo_ano', 'veiculo_placa', 'veiculo_renavam', 'veiculo_chassi'],
];

/**
 * Descrição curta (pro PROMPT, não pra tela) do que cada tipo de slot
 * espera — usada só pra IA se autocorrigir sobre o tipo do documento, ver
 * `parece_ser_esse_documento` abaixo.
 */
const EXTRACAO_DOCUMENTO_ESPERADO_DESCRICAO = [
    'cnh'                    => 'uma CNH (Carteira Nacional de Habilitação) ou documento de identidade com foto (RG) — documento de uma PESSOA, nunca do veículo',
    'comprovante_endereco'   => 'um comprovante de endereço — qualquer conta, fatura ou BOLETO (luz, água, telefone, internet, condomínio, cartão de crédito, financiamento etc.) desde que mostre um endereço, em nome de alguém — não precisa ser em nome do próprio cliente (pode ser de um familiar, por exemplo)',
    'contrato_financiamento' => 'um contrato de financiamento de veículo com banco/financeira',
    'crlv'                   => 'um CRLV (Certificado de Registro e Licenciamento de Veículo — documento oficial do VEÍCULO, pode ser o CRLV-e digital)',
];

function extracaoDocumentoPrompt(string $tipo): string {
    // 17/09/2026, achado real de operação ("consultor subiu documento do
    // carro no lugar da cnh") — antes disso a IA só tentava extrair os
    // campos esperados, sem nunca checar se o documento era realmente
    // aquele tipo; olhando um CRLV com o prompt de CNH, ela podia (o CRLV
    // também tem "nome do proprietário") extrair um nome de verdade — só
    // que o nome do DONO ANTERIOR do carro, não do cliente atual — e esse
    // valor errado ia direto pro cadastro via fill-if-empty, sem ninguém
    // perceber. Todo prompt agora pede 2 coisas: os campos de sempre E uma
    // autoidentificação honesta ("isso realmente parece ser esse tipo de
    // documento?") — ver extrairDadosDocumentoComIA()/aplicarDadosExtraidosDocumento()
    // pra como isso trava a aplicação dos campos quando bate errado.
    $esperado = EXTRACAO_DOCUMENTO_ESPERADO_DESCRICAO[$tipo] ?? '';
    $checagemTipo = "\n\nANTES de extrair qualquer campo, confira se esse arquivo é MESMO {$esperado}. "
        . "Se NÃO for — por exemplo, é um documento de outro tipo (do veículo em vez da pessoa, ou vice-versa, "
        . "ou qualquer outra coisa) — marque \"parece_ser_esse_documento\": false e descreva em poucas palavras, "
        . "em \"tipo_real_se_diferente\", o que ele realmente parece ser (ex: \"CRLV (documento do veículo)\", "
        . "\"comprovante de endereço\", \"contrato de financiamento\"); nesse caso pode deixar os outros campos vazios. "
        . "Se for mesmo o documento certo, marque \"parece_ser_esse_documento\": true e deixe \"tipo_real_se_diferente\" vazio.";

    return match ($tipo) {
        // 01/10/2026, achado real (José mandou uma CNH de verdade pra testar —
        // modelo digital novo do SENATRAN, com QR code): nessa CNH o RG
        // aparece NUM CAMPO SÓ junto com a sigla do órgão emissor e a UF
        // ("47742409 SSP SP", rotulado "Doc. Identidade / Órgão Emissor / UF")
        // — o prompt antigo só pedia "rg" sem explicar isso, deixando a IA
        // sem pista de onde separar o número da sigla/UF, e sem nenhuma
        // instrução contra "completar"/encurtar um dígito incerto. Reforçado
        // com a localização exata de cada campo (inclusive esse formato
        // combinado) e uma regra explícita: número incompleto é pior que
        // vazio. ⚠️ Mudança de prompt (julgamento de IA) não é testável
        // contra servidor fake — validação real só no próximo CNH de
        // verdade — mas o campo "cpf" ganhou TAMBÉM uma trava de código
        // (ver aplicarDadosExtraidosDocumento() abaixo): CPF brasileiro tem
        // sempre EXATAMENTE 11 dígitos, invariante confiável (diferente do
        // RG, que varia por estado) — um CPF com contagem de dígitos errada
        // nunca mais é aplicado, mesmo que a IA leia errado de novo.
        'cnh' => "Leia esta CNH (Carteira Nacional de Habilitação) ou documento de identidade com foto e extraia os dados abaixo. NUNCA invente informação — se não conseguir ler algum campo com certeza, deixe como string vazia \"\".{$checagemTipo}\n\n"
            . "Atenção, alguns campos às vezes aparecem combinados na mesma linha do documento — nunca confundir um com o outro:\n"
            . "- \"cpf\": CPF do titular, sempre 11 dígitos (campo rotulado \"CPF\", formato XXX.XXX.XXX-XX — copie como estiver escrito, com ou sem pontuação).\n"
            . "- \"rg\": número do documento de identidade (RG). Em algumas CNHs — inclusive o modelo digital mais novo — esse número vem junto da sigla do órgão emissor e da UF NA MESMA linha, num campo tipo \"Doc. Identidade / Órgão Emissor / UF\" (ex: \"47742409 SSP SP\") — extraia SÓ o número do RG, nunca a sigla (SSP, DETRAN etc.) nem a UF junto.\n"
            . "- \"cnh\": número de REGISTRO da própria carteira (campo \"Nº Registro\", geralmente 11 dígitos) — não confundir com o CPF, que tem tamanho parecido mas é outro campo, em outro lugar do documento.\n\n"
            . "IMPORTANTE: leia cada número dígito por dígito, com cuidado. NUNCA encurte, arredonde ou complete um número — se não tiver certeza absoluta de TODOS os dígitos de um campo, deixe esse campo inteiro vazio em vez de arriscar um valor incompleto ou errado (um número incompleto é pior que vazio, porque parece confiável sem ser).\n\n"
            . "Responda APENAS um JSON, sem texto fora dele nem markdown, no formato exato:\n"
            . '{"parece_ser_esse_documento":true,"tipo_real_se_diferente":"","nome": "", "cpf": "", "rg": "", "cnh": ""}',

        'comprovante_endereco' => "Leia este comprovante de endereço — pode ser qualquer conta, fatura ou BOLETO (luz, água, telefone, internet, condomínio, cartão de crédito, financiamento etc.), desde que mostre um endereço — e extraia o endereço completo (rua, número, bairro, cidade, estado, CEP — o que estiver visível, numa linha só). Um boleto de cobrança é um comprovante de endereço válido, não é um tipo de documento diferente. NUNCA invente informação — se não conseguir ler com certeza, deixe vazio.{$checagemTipo}\n\n"
            . "Responda APENAS um JSON, sem texto fora dele nem markdown, no formato exato:\n"
            . '{"parece_ser_esse_documento":true,"tipo_real_se_diferente":"","endereco": ""}',

        'contrato_financiamento' => "Leia este contrato de financiamento de veículo (com banco/financeira) e extraia o que estiver visível dos campos abaixo. NUNCA invente informação — campo não legível fica como string vazia \"\".{$checagemTipo}\n\n"
            . "Responda APENAS um JSON, sem texto fora dele nem markdown, no formato exato:\n"
            . '{"parece_ser_esse_documento":true,"tipo_real_se_diferente":"","banco_financiamento":"","veiculo_marca":"","veiculo_modelo":"","veiculo_ano":"","veiculo_placa":"","veiculo_renavam":"","veiculo_chassi":"","valor_parcela":"","parcelas_restantes":"","contrato_financiamento_numero":""}' . "\n"
            . '"valor_parcela" em número, ex: 850.50 (sem "R$", sem separador de milhar). "parcelas_restantes" só o número inteiro de parcelas que ainda faltam pagar, se estiver explícito no contrato.',

        'crlv' => "Leia este CRLV (Certificado de Registro e Licenciamento de Veículo, documento oficial do veículo — pode ser o CRLV-e digital) e extraia os dados abaixo. NUNCA invente informação — campo não legível fica como string vazia \"\".{$checagemTipo}\n\n"
            . "Responda APENAS um JSON, sem texto fora dele nem markdown, no formato exato:\n"
            . '{"parece_ser_esse_documento":true,"tipo_real_se_diferente":"","veiculo_marca":"","veiculo_modelo":"","veiculo_ano":"","veiculo_placa":"","veiculo_renavam":"","veiculo_chassi":""}' . "\n"
            . '"veiculo_ano" é o ano-modelo do veículo (ou ano de fabricação/modelo, o que estiver mais visível).',

        default => '',
    };
}

/**
 * Chama a IA pra ler 1 documento já salvo e devolve os campos previstos
 * pro tipo dele (array associativo, valor '' quando a IA não leu/não
 * tinha certeza), MAIS 2 chaves de metadado sobre o tipo do documento em
 * si (17/09/2026, ver extracaoDocumentoPrompt()):
 *   '_documento_correto' => bool — false quando a IA identificou que o
 *      arquivo NÃO é o tipo esperado pra esse slot (ex: CRLV no lugar da
 *      CNH). Ausência do campo na resposta da IA (nunca perguntou/não
 *      respondeu) conta como true — nunca bloqueia por falta de sinal,
 *      só quando a IA disse explicitamente que está errado.
 *   '_tipo_real_se_diferente' => string — o que a IA acha que o
 *      documento realmente é, só preenchido quando '_documento_correto'
 *      é false.
 * Prefixo `_` nos dois de propósito — aplicarDadosExtraidosDocumento()
 * só reconhece nomes de campo de verdade (nome/cpf/veiculo_marca/etc),
 * então esses dois nunca acabam gravados em `clientes`/`oportunidades`
 * por engano, mesmo passando pelo mesmo array.
 * Nunca lança — falha de rede/API/parse vira array vazio, igual ao padrão
 * do resto do projeto (provedor externo fora do ar nunca trava o fluxo
 * principal).
 */
function extrairDadosDocumentoComIA(string $tipo, array $arquivo): array {
    // 01/12/2026 — fallback sem IA (includes/extracao_local.php): se a IA
    // falhar/não tiver chave, ou deixar CPF/placa/RENAVAM/chassi/ano/registro
    // vazio, lê o texto do PDF e preenche só esses campos (conferidos por
    // regra fixa). Foto não tem texto: aí só a IA lê.
    $ia = _extrairDadosDocumentoGemini($tipo, $arquivo);
    try {
        $local = extrairDadosDocumentoSemIA($tipo, $arquivo);
    } catch (Throwable $e) {
        $local = [];
    }
    if (!$local) return $ia;
    if (!$ia) {
        $temAlgo = !$local['_documento_correto'];
        foreach ($local as $k => $v) if ($k[0] !== '_' && $v !== '') $temAlgo = true;
        return $temAlgo ? $local : [];
    }
    if (!$ia['_documento_correto']) return $ia;
    foreach ($local as $k => $v) {
        if ($k[0] !== '_' && $v !== '' && ($ia[$k] ?? '') === '') $ia[$k] = $v;
    }
    return $ia;
}

function _extrairDocumentoOpenAIImagem(string $prompt, array $arquivo): string {
    $mime = strtolower((string)($arquivo['mime'] ?? ''));
    if (!in_array($mime, ['image/jpeg', 'image/jpg', 'image/png', 'image/webp', 'image/gif'], true)) return '';
    $key = getConfig('openai_api_key') ?: '';
    if (!$key || !function_exists('openaiChatCompletion')) return '';
    $mensagens = [['role' => 'user', 'content' => [
        ['type' => 'text', 'text' => $prompt],
        ['type' => 'image_url', 'image_url' => ['url' => 'data:' . ($mime === 'image/jpg' ? 'image/jpeg' : $mime) . ';base64,' . base64_encode($arquivo['content'])]],
    ]]];
    $r = openaiChatCompletion($mensagens, $key, getConfig('openai_model') ?: 'gpt-4o-mini', 800, 0.1, 45);
    return is_array($r) ? '' : $r;
}

function _extrairDadosDocumentoGemini(string $tipo, array $arquivo): array {
    $campos = EXTRACAO_DOCUMENTO_CAMPOS[$tipo] ?? [];
    if (!$campos) return [];
    // 09/11/2026 — upload subiu pra 40MB; o Gemini só aceita mídia inline até
    // ~20MB. Arquivo maior é salvo normal, só não passa pela leitura da IA.
    if (strlen((string)($arquivo['content'] ?? '')) > 18 * 1024 * 1024) return [];

    $geminiKey = getConfig('gemini_api_key') ?: '';
    if (!$geminiKey) return [];

    $prompt = extracaoDocumentoPrompt($tipo);
    if (!$prompt) return [];

    $resposta = geminiCallComMidia(
        $prompt, $arquivo['mime'], base64_encode($arquivo['content']),
        $geminiKey, getConfig('gemini_model') ?: 'gemini-3.5-flash-lite', 800, 0.1, 45
    );
    // 03/12/2026 — Gemini fora (sem crédito, chave, instabilidade): foto tenta
    // o GPT (gpt-4o-mini lê imagem). PDF continua só Gemini + leitura sem IA.
    if ($resposta === '') $resposta = _extrairDocumentoOpenAIImagem($prompt, $arquivo);
    if ($resposta === '') return [];

    // A IA às vezes envolve o JSON em ```json ... ``` mesmo pedindo texto
    // puro, ou deixa vírgula sobrando antes de "}" — mesma robustez já
    // validada em produção no JurídicoSaaS (api/financeiro-ler-comprovante.php).
    $limpo = preg_replace('/```(?:json)?/i', '', $resposta);
    preg_match('/\{[\s\S]*\}/', $limpo, $m);
    $bruto = trim($m[0] ?? '');
    $dados = json_decode($bruto, true);
    if (!is_array($dados)) {
        $tentativa = preg_replace('/,(\s*[}\]])/', '$1', $bruto);
        $tentativa = str_replace(["\u{201C}", "\u{201D}", "\u{2018}", "\u{2019}"], ['"', '"', "'", "'"], $tentativa);
        $dados = json_decode($tentativa, true);
    }
    if (!is_array($dados)) return [];

    $resultado = [];
    foreach ($campos as $campo) {
        $resultado[$campo] = trim((string)($dados[$campo] ?? ''));
    }
    $resultado['_documento_correto'] = !array_key_exists('parece_ser_esse_documento', $dados) || $dados['parece_ser_esse_documento'] !== false;
    $resultado['_tipo_real_se_diferente'] = trim((string)($dados['tipo_real_se_diferente'] ?? ''));
    return $resultado;
}

/**
 * Aplica os dados extraídos de 1 documento — "fill-if-empty" (nunca
 * sobrescreve o que já existia, seja de uma etapa anterior do wizard ou
 * de dados já coletados na qualificação por IA do bloco 3). Campos de
 * identidade/endereço vão pra `clientes`; campos do veículo/financiamento
 * vão pra `oportunidades` (mesmas tabelas que atualizarDadosPessoaisCliente()
 * e a tela do consultor em admin/oportunidade.php já usam).
 */
function aplicarDadosExtraidosDocumento(int $clienteId, int $oportunidadeId, string $tipo, array $dados): void {
    if (!$dados) return;
    $db = getDB();

    $camposCliente = ['nome', 'cpf', 'rg', 'cnh', 'endereco'];
    $camposOportunidade = [
        'banco_financiamento', 'veiculo_marca', 'veiculo_modelo', 'veiculo_ano',
        'veiculo_placa', 'veiculo_renavam', 'veiculo_chassi',
        'valor_parcela', 'parcelas_restantes', 'contrato_financiamento_numero',
    ];

    $setsCliente = []; $paramsCliente = [];
    $setsOp = []; $paramsOp = [];

    foreach ($dados as $campo => $valorBruto) {
        $valor = trim((string)$valorBruto);
        if ($valor === '') continue;

        // 01/10/2026, achado real (CNH modelo digital novo do SENATRAN,
        // RG combinado com sigla do órgão/UF na mesma linha — ver prompt
        // acima) — CPF/RG vindo incompleto da IA sempre passava direto pro
        // fill-if-empty, sem checagem nenhuma. CPF brasileiro é invariante
        // confiável (SEMPRE 11 dígitos, nunca mais nunca menos) — diferente
        // de RG, que varia de dígitos por estado e não tem um tamanho fixo
        // pra validar contra. Um "cpf" com contagem de dígitos errada
        // (truncado, ou a IA confundiu com outro campo do documento) nunca
        // é aplicado — fica vazio pro cliente/consultor revisar e digitar
        // na tela, em vez de gravar silenciosamente um CPF errado via
        // fill-if-empty (regra #3: número incompleto é pior que vazio).
        if ($campo === 'cpf' && strlen(preg_replace('/\D/', '', $valor)) !== 11) {
            continue;
        }

        if (in_array($campo, $camposCliente, true)) {
            $setsCliente[] = "{$campo} = CASE WHEN {$campo} IS NULL OR {$campo} = '' THEN ? ELSE {$campo} END";
            $paramsCliente[] = $valor;
        } elseif ($campo === 'valor_parcela') {
            $num = str_replace(',', '.', $valor);
            if (!is_numeric($num)) continue;
            $setsOp[] = "valor_parcela = CASE WHEN valor_parcela IS NULL THEN ? ELSE valor_parcela END";
            $paramsOp[] = (float)$num;
        } elseif ($campo === 'parcelas_restantes') {
            if (!is_numeric($valor)) continue;
            $setsOp[] = "parcelas_restantes = CASE WHEN parcelas_restantes IS NULL THEN ? ELSE parcelas_restantes END";
            $paramsOp[] = (int)$valor;
        } elseif (in_array($campo, $camposOportunidade, true)) {
            $setsOp[] = "{$campo} = CASE WHEN {$campo} IS NULL OR {$campo} = '' THEN ? ELSE {$campo} END";
            $paramsOp[] = $valor;
        }
    }

    if ($setsCliente) {
        $paramsCliente[] = $clienteId;
        $db->prepare("UPDATE clientes SET " . implode(', ', $setsCliente) . " WHERE id = ?")->execute($paramsCliente);
    }
    if ($setsOp) {
        $paramsOp[] = $oportunidadeId;
        $db->prepare("UPDATE oportunidades SET " . implode(', ', $setsOp) . " WHERE id = ?")->execute($paramsOp);
    }
}

const EXTRACAO_DOCUMENTO_LABELS = [
    'nome' => 'Nome', 'cpf' => 'CPF', 'rg' => 'RG', 'cnh' => 'Nº da CNH', 'endereco' => 'Endereço',
    'banco_financiamento' => 'Banco financiador', 'veiculo_marca' => 'Marca do veículo',
    'veiculo_modelo' => 'Modelo do veículo', 'veiculo_ano' => 'Ano do veículo', 'veiculo_placa' => 'Placa',
    'veiculo_renavam' => 'Renavam', 'veiculo_chassi' => 'Chassi', 'valor_parcela' => 'Valor da parcela',
    'parcelas_restantes' => 'Parcelas restantes', 'contrato_financiamento_numero' => 'Nº do contrato de financiamento',
];

/**
 * Compara o que a IA leu no documento com o que já estava cadastrado
 * (digitado numa etapa anterior do wizard OU coletado antes na qualificação
 * por IA do bloco 3, via WhatsApp — esse já é confiável, não precisa
 * revalidar). Pedido explícito do José/Jean: se o cliente subir um
 * comprovante de outra pessoa ou um contrato de financiamento de outro
 * veículo, isso tem que aparecer — aplicarDadosExtraidosDocumento() sozinha
 * NUNCA pegaria isso (só preenche campo vazio, nunca compara com o que já
 * existe). Aponta a divergência (nunca bloqueia — decisão de negócio é
 * sempre do consultor, regra #3 do CLAUDE.md), retorna lista de frases
 * pronta pra mostrar/logar; array vazio = nada divergente.
 */
function compararDivergenciasDocumento(array $dadosAtuais, array $dadosExtraidos): array {
    $normaliza = fn($v) => mb_strtolower(trim((string)preg_replace('/\s+/', ' ', (string)$v)));
    $soDigitos = fn($v) => preg_replace('/\D/', '', (string)$v);
    $soNumero  = fn($v) => is_numeric(str_replace(',', '.', (string)$v)) ? (float)str_replace(',', '.', (string)$v) : null;

    $divergencias = [];
    foreach ($dadosExtraidos as $campo => $novoValor) {
        $novoValor = trim((string)$novoValor);
        if ($novoValor === '') continue;
        $valorAtual = trim((string)($dadosAtuais[$campo] ?? ''));
        if ($valorAtual === '') continue; // nada cadastrado ainda — é preenchimento normal, não divergência

        if (in_array($campo, ['cpf'], true) && $soDigitos($novoValor) === $soDigitos($valorAtual)) continue;
        if (in_array($campo, ['valor_parcela', 'parcelas_restantes'], true)) {
            $a = $soNumero($novoValor); $b = $soNumero($valorAtual);
            if ($a !== null && $b !== null && abs($a - $b) < 0.01) continue;
        } elseif ($normaliza($novoValor) === $normaliza($valorAtual)) {
            continue;
        }

        $label = EXTRACAO_DOCUMENTO_LABELS[$campo] ?? $campo;
        $divergencias[] = "{$label}: já tínhamos \"{$valorAtual}\", o documento mostra \"{$novoValor}\".";
    }
    return $divergencias;
}

/**
 * Lê o documento da "puxada" de débitos do veículo (consulta DETRAN/
 * despachante: IPVA, licenciamento, multas) e devolve o que encontrou —
 * 27/10/2026, "adicionar documento da puxada aí já preenche automático".
 * Retorna null se não deu pra ler. Nunca inventa: valor não visível = null.
 * ['existem' => bool|null, 'ipva' => ?float, 'licenciamento' => ?float,
 *  'multas' => ?float, 'referencias' => string, 'parece_debitos' => bool]
 */
function extrairDebitosVeiculoComIA(array $arquivo): ?array {
    $key = getConfig('gemini_api_key') ?: '';
    if (!$key) return null;
    $prompt = "Este arquivo deve ser uma consulta de débitos de um veículo no Brasil (DETRAN, Sefaz, despachante "
        . "ou similar). Leia e responda SÓ com um JSON, sem texto antes ou depois:\n"
        . "{\"parece_consulta_de_debitos\": true|false, \"existem_debitos\": true|false|null, "
        . "\"ipva\": número ou null, \"licenciamento\": número ou null, \"multas\": número ou null, "
        . "\"referencias\": \"texto\"}\n"
        . "Regras: valores em reais como número (ex: 1234.56), somando todos os itens de cada tipo em aberto. "
        . "\"multas\" soma todas as multas em aberto. Use null quando o documento não mostrar aquele tipo — nunca invente. "
        . "\"existem_debitos\": true se houver qualquer IPVA, licenciamento ou multa em aberto; false se o documento "
        . "disser que não há débitos (\"nada consta\", tudo pago); null se não der pra saber. "
        . "\"referencias\": lista curta e objetiva de cada débito em aberto, um por linha, com tipo, ano/exercício ou "
        . "data, número do auto (multa) e valor — ex: \"IPVA 2025 — R$ 1.230,00\". Vazio se não houver débito.";
    $resposta = geminiCallComMidia($prompt, $arquivo['mime'], base64_encode($arquivo['content']),
        $key, getConfig('gemini_model') ?: 'gemini-3.5-flash-lite', 800, 0.1, 45);
    if ($resposta === '') return null;
    $limpo = preg_replace('/```(?:json)?/i', '', $resposta);
    preg_match('/\{[\s\S]*\}/', $limpo, $m);
    $d = json_decode(preg_replace('/,(\s*[}\]])/', '$1', trim($m[0] ?? '')), true);
    if (!is_array($d)) return null;
    $num = fn($v) => is_numeric($v) ? max(0.0, (float)$v) : null;
    return [
        'parece_debitos' => ($d['parece_consulta_de_debitos'] ?? true) !== false,
        'existem' => is_bool($d['existem_debitos'] ?? null) ? $d['existem_debitos'] : null,
        'ipva' => $num($d['ipva'] ?? null),
        'licenciamento' => $num($d['licenciamento'] ?? null),
        'multas' => $num($d['multas'] ?? null),
        'referencias' => trim((string)($d['referencias'] ?? '')),
    ];
}

/**
 * 27/10/2026, "consultor sobe o comprovante — pegar valor do comprovante".
 * Lê valor/data de um comprovante de pagamento (PIX, boleto, recibo).
 * Nunca inventa: sem valor legível devolve valor=null.
 * ['parece_comprovante' => bool, 'valor' => ?float, 'data' => ?string Y-m-d, 'descricao' => string]
 */
function extrairValorComprovanteComIA(array $arquivo): ?array {
    $key = getConfig('gemini_api_key') ?: '';
    if (!$key) return null;
    $prompt = "Este arquivo deve ser um comprovante de pagamento (PIX, boleto pago, transferência, recibo ou nota). "
        . "Responda SÓ com um JSON, sem texto antes ou depois:\n"
        . "{\"parece_comprovante\": true|false, \"valor\": número ou null, \"data\": \"AAAA-MM-DD\" ou null, \"descricao\": \"texto curto\"}\n"
        . "Regras: \"valor\" é o valor TOTAL pago em reais como número (ex: 89.90). Use null se não estiver legível — nunca invente. "
        . "\"data\" é a data do pagamento. \"descricao\": quem recebeu / o que foi pago, em poucas palavras.";
    $resposta = geminiCallComMidia($prompt, $arquivo['mime'], base64_encode($arquivo['content']),
        $key, getConfig('gemini_model') ?: 'gemini-3.5-flash-lite', 400, 0.1, 45);
    if ($resposta === '') return null;
    $limpo = preg_replace('/```(?:json)?/i', '', $resposta);
    preg_match('/\{[\s\S]*\}/', $limpo, $m);
    $d = json_decode(preg_replace('/,(\s*[}\]])/', '$1', trim($m[0] ?? '')), true);
    if (!is_array($d)) return null;
    $data = (string)($d['data'] ?? '');
    return [
        'parece_comprovante' => ($d['parece_comprovante'] ?? true) !== false,
        'valor' => is_numeric($d['valor'] ?? null) && (float)$d['valor'] > 0 ? round((float)$d['valor'], 2) : null,
        'data' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $data) && strtotime($data) ? $data : null,
        'descricao' => mb_substr(trim((string)($d['descricao'] ?? '')), 0, 120),
    ];
}
