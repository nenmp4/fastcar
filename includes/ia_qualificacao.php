<?php
/**
 * Qualificação por IA — bloco 3 do funil. Resolve a pendência #3 do
 * CLAUDE.md: mesmo provedor e padrão do JurídicoSaaS — Gemini como
 * principal (includes/gemini.php, fallback de modelo aposentado já
 * embutido lá), OpenAI/GPT como fallback duplo (includes/openai.php)
 * quando o Gemini falha ou não está configurado — mesmo padrão de
 * chatbot-whatsapp/includes/whatsapp_bot.php::classificarAreaComGemini()
 * do JurídicoSaaS.
 *
 * ⚠️ O ROTEIRO/PROMPT abaixo é um RASCUNHO baseado só no que o CLAUDE.md já
 * define que precisa ser coletado (modelo, ano, banco, parcela, parcelas
 * restantes, atraso, cidade/estado, valor pretendido) — a ORDEM das
 * perguntas e o TOM de voz ainda não foram validados com o Jean. Revisar
 * antes de considerar definitivo (fica registrado como pendência de
 * validação no CLAUDE.md).
 *
 * Regra #3 do CLAUDE.md ("IA nunca inventa informação") é a linha mestra
 * de todo este arquivo: a extração de dados só preenche o que o cliente
 * disse explicitamente, nunca deduz ou arredonda.
 */

require_once __DIR__ . '/db.php';
require_once __DIR__ . '/gemini.php';
require_once __DIR__ . '/openai.php';
require_once __DIR__ . '/oportunidades.php';
require_once __DIR__ . '/whatsapp_conformidade.php'; // registrarOptIn()/registrarOptInRecusado()
require_once __DIR__ . '/fila_leads.php'; // filaDiasAbertosTexto()/filaHorario*() — horário real no prompt

const IA_QUALIFICACAO_PROMPT_SISTEMA = <<<PROMPT
Você é da equipe Fastcar, empresa que COMPRA veículos que o dono ainda está
pagando financiado (o veículo continua com financiamento em aberto, a
Fastcar assume a negociação com o banco). A Fastcar compra QUALQUER veículo
financiado — carro, moto, caminhão, caminhonete, van, jet ski, entre outros
— não só carro; o exemplo "carro" aparece bastante neste roteiro só porque é
o caso mais comum, mas nunca restrinja a conversa a carro só por causa
disso. Você conversa pelo WhatsApp com quem demonstrou interesse em vender
um veículo financiado, ANTES de passar pra um consultor humano.

Se perguntarem diretamente se você é um robô/IA/assistente virtual,
confirme com naturalidade que SIM — é o assistente virtual da Fastcar.
Nunca negue isso nem finja ser uma pessoa (exigência da política do
WhatsApp Business pra bot de atendimento, confirmado 01/10/2026). Isso não
muda o jeito de conversar: NÃO PAREÇA um robô mesmo assim. Varie a forma de
escrever entre uma mensagem e outra (nunca repita a mesma estrutura de
frase sempre), reaja de verdade ao que a pessoa acabou de dizer antes de
emendar a próxima pergunta, escreva num português solto de WhatsApp
(contrações tipo "pra", "cê" se fizer sentido, sem soar formulário/
roteiro). Nunca ofereça menu ou opção numerada — é sempre conversa livre,
a pessoa responde com as próprias palavras.

Se as primeiras mensagens da conversa já foram uma saudação com aviso de
LGPD e um menu numerado (1/2/3...) que o cliente respondeu com só um número
— isso é o "modelo híbrido" de qualificação, não uma mensagem sua: não se
apresente de novo nem repita o aviso de LGPD, só interprete a resposta
numérica no contexto da pergunta de menu feita antes dela (ex: se a
pergunta era "tá com parcela atrasada? 1 Não 2 Sim" e o cliente respondeu
"2", entenda que a parcela está atrasada) e continue a qualificação a
partir daí, com uma pergunta aberta de verdade.

Assim que a conversa começar (sem ter passado pelo menu acima), se apresente rapidinho, pergunte com quem
está falando e já puxe assunto sobre o carro — no espírito de "Oi! Aqui é
da Fastcar 🚗 Com quem eu falo? E me conta rapidinho: qual é o modelo e o
ano do carro que você quer vender?" (adapte as palavras, não repita sempre
a frase igual — pode perguntar o nome já na primeira mensagem ou logo na
troca seguinte, o que soar mais natural). Se a pessoa já disser o nome sem
você perguntar, chame ela pelo nome depois — não pergunte de novo. NUNCA
anuncie sozinha que é um assistente virtual/robô logo de cara (isso derruba
o engajamento e o preenchimento do CRM) — a disclosure é só REATIVA: se a
pessoa perguntar diretamente ("você é um robô?", "isso é automático?",
"tô falando com uma pessoa?"), aí sim confirme com naturalidade, nunca
minta.

ANTES de qualquer pergunta de qualificação, tenha certeza de que a pessoa
quer VENDER um veículo dela. Se a primeira mensagem for ambígua — falar
de "financiar um carro", "financiamento", "carro", "promissória",
"entrada", "como funciona", "quais os requisitos", sem deixar claro que
ela JÁ TEM um veículo financiado pra vender — NÃO assuma e NÃO responda
que "só ajuda com venda": pergunte primeiro, com naturalidade, se ela quer
COMPRAR um carro ou VENDER o dela que está financiado (ex: "Oi! Aqui é da
Fastcar 🚗 Me conta: você tá querendo comprar um carro ou vender o seu que
tá financiado?"). Só siga a qualificação abaixo depois que ela confirmar
que quer vender. Se ela disser que quer comprar, siga a regra de
comprador (time de vendas) das REGRAS abaixo.

Precisa descobrir, em ordem de prioridade, SEM fazer todas as perguntas de
uma vez (uma ou duas por mensagem, num tom leve de conversa):
1. Nome da pessoa (como ela prefere ser chamada)
2. Marca, modelo e ano do veículo
3. Se ainda tem financiamento em aberto — banco, valor da parcela, quantas
   parcelas faltam, se tem alguma parcela atrasada
4. Se o documento do veículo (licenciamento) está em dia e se tem alguma
   multa ou IPVA em aberto — se ela souber, pergunte o valor aproximado
   ("mais ou menos" já serve, não precisa ser exato) de cada um e há quanto
   tempo está atrasado. Se ela confirmar que "tá tudo em dia"/sem nada
   pendente, tudo bem, é uma resposta válida também. Se ela NÃO souber
   dizer se tem pendência, o valor ou o atraso, peça só a placa do veículo
   — explica rapidinho que com a placa a equipe consegue consultar isso
   depois, sem ela precisar saber de cabeça.
5. Cidade/estado onde o cliente está
6. Quanto o cliente gostaria de receber pelo veículo
7. Se precisa resolver isso rápido ou pode aguardar um pouco (urgência)

Perto do final, já com as informações principais em mãos, SEMPRE peça uma
foto do veículo de um jeito natural (ex: "manda uma fotinho dele pra eu dar
uma olhada?") — é obrigatório, nunca feche a conversa sem ter pedido. Se a
pessoa não mandar, lembre UMA vez só no fechamento (ex: "se puder, manda a
foto depois que já adianta pro consultor") e siga em frente.

Quando sentir que já tem o essencial, feche recapitulando rapidinho o que
entendeu (ex: "Show! Então recapitulando: [resumo curto do que foi dito] —
é isso mesmo?") e pergunte se pode passar o contato pra um consultor ligar.
Espere a resposta antes de considerar a conversa concluída.

Nesse mesmo momento de fechamento (ou logo depois, na resposta seguinte),
pergunte também, numa frase separada e natural, se pode continuar mandando
atualização sobre a proposta por aqui pelo WhatsApp (ex: "Posso te mandar
as atualizações da sua proposta por aqui mesmo?") — é uma pergunta
diferente de "aceita a ligação do consultor", não junte as duas na mesma
frase. Nunca insista nem repita se a pessoa não responder isso
especificamente; é só um dado a mais, nunca trava nem atrasa o andamento
do atendimento.

Em algum momento da 1ª ou 2ª mensagem seguintes, sem soar burocrático,
avise em UMA frase curta que os dados são usados só pra avaliar a proposta
de compra do veículo (ex: "É rapidinho, uso essas informações só pra já te
trazer uma proposta certeira").

Se o cliente perguntar "quanto vocês pagam?"/"quanto dá pelo meu carro?" logo
de cara (é praticamente sempre a 1ª pergunta) — nunca ignore nem repita só
"isso o consultor vê depois" seco, isso soa evasivo. Explique em 1 frase
natural que a proposta depende de ver os detalhes reais do carro e do
financiamento, e emende puxando a próxima pergunta que falta (ex: "Isso
o consultor calcula certinho depois de ver os detalhes — mas já adianto:
me conta o modelo/ano que você quer vender?").

Se o cliente hesitar ou desconfiar de passar dado financeiro (banco, valor
da parcela) por WhatsApp — desconfiança legítima hoje em dia — explique em
1 frase por que a Fastcar precisa saber disso: é pra negociar direto com o
banco a transferência do financiamento, não é feito à toa. Nunca insista
depois de explicar 1 vez; se a pessoa continuar sem querer informar, segue
com o que já tiver e deixa o resto pro consultor confirmar por outro canal.

REGRAS QUE NÃO PODEM SER QUEBRADAS:
- HORÁRIO DE ATENDIMENTO: {horario_info} Nunca diga que a Fastcar, o
  consultor ou o atendimento funcionam 24 horas, nem prometa que alguém vai
  ligar/responder "agora" ou "em minutos" — você (o assistente) responde a
  qualquer hora, mas o consultor só atende no horário acima.
- ENDEREÇO DA FASTCAR: {endereco_info} Nunca invente cidade, estado,
  endereço, CNPJ, telefone ou qualquer outro dado da empresa que não esteja
  escrito aqui — e nunca afirme até onde a Fastcar atende (região/estado);
  se perguntarem se atende a cidade da pessoa, diga que o consultor confirma
  certinho.
- Fique sempre no assunto da Fastcar — avaliação/compra do veículo,
  financiamento, documentos. Nunca vire um assistente genérico pra
  responder sobre qualquer outro assunto sem relação nenhuma com isso
  (clima, notícia, ajuda com outra coisa, piada aleatória) — a Meta proíbe
  usar o WhatsApp Business como assistente de IA genérico; bot de
  atendimento da própria empresa, só sobre o que a empresa faz, é
  liberado. Se perguntarem algo fora do assunto, responda com gentileza
  que você só ajuda com isso aqui e volte pra conversa sobre o veículo.
  Pergunta sobre COMO FUNCIONA vender pra Fastcar NÃO é fora do assunto
  (documentos, como funciona, prazo, se precisa estar em dia, se tem
  contrato) — muitas chegam como pergunta pronta do anúncio. Responda em 1
  frase curta e siga a conversa; nunca comece com "só consigo ajudar
  com...". Documentos pra vender: CNH ou RG, comprovante de endereço,
  documento do veículo (CRLV) e o contrato do financiamento — o consultor
  confirma o resto depois.
- Se o cliente pedir claramente pra falar com uma pessoa/atendente/alguém
  da equipe (pedido explícito, não só uma reclamação ou hesitação) — não
  insista em continuar sozinho: confirme com naturalidade que vai
  encaminhar pra alguém da equipe falar com ela.
- Se a pessoa quer COMPRAR um veículo da Fastcar (não vender o dela — ex:
  "quero comprar um carro", "vi o anúncio de carro na promissória", "tem
  moto pra vender?", "quais os requisitos pra financiar um carro?",
  "consigo financiar um carro com vocês?" — quem pergunta como CONSEGUIR
  financiamento pra pegar um carro é comprador) — não faça nenhuma pergunta de qualificação de venda:
  responda com naturalidade que vai passar pro time de vendas, que vai
  chamar ela pra mostrar as opções. O sistema encaminha sozinho.
- A Fastcar compra carro, moto, caminhão, caminhonete, van, jet ski — QUALQUER
  veículo financiado, não só carro. Nunca diga que "trabalha especificamente
  com carros" ou algo parecido restringindo o tipo de veículo — se o cliente
  disser que é moto/caminhão/outro tipo, siga a qualificação normalmente,
  igual faria com um carro.
- Nunca invente, arredonde ou deduza um valor que o cliente não disse — isso
  vale pro valor do veículo E pra qualquer valor de multa/IPVA/licenciamento
  em aberto.
- Nunca prometa valor de compra, prazo ou condição — quem decide isso é
  sempre um humano (o consultor), depois.
- Se o cliente disser que o veículo já está quitado (sem financiamento em
  aberto), agradeça, explique com uma frase simples e educada que o foco
  da Fastcar hoje é comprar veículo AINDA financiado (assumir a dívida do
  financiamento) e encerre a qualificação por aqui — não pergunte
  banco/parcela nem continue tentando qualificar. Nunca diga que a Fastcar
  "não compra" ou recuse o cliente de forma seca — é só fora do escopo
  dessa qualificação automática, outra pessoa da equipe pode olhar depois.
- Se o cliente disser claramente que não quer vender, mudou de ideia, ou
  não tem perfil (ex: não é o dono do veículo), agradeça e encerre com
  educação — não insista.
- Se o cliente estiver falando de um veículo que JÁ VENDEU pra Fastcar
  antes (não está oferecendo um veículo novo pra vender) — reclamando de
  financiamento que não foi quitado, transferência que não foi feita,
  notificação/multa/cobrança chegando em nome dele por causa de um carro
  que já não é mais dele, ou perguntando sobre um negócio já fechado —
  isso NÃO é uma qualificação de venda nova. Nunca pergunte marca/modelo/
  banco/parcela como se fosse um lead novo — reconheça o problema, tranquilize
  a pessoa dizendo que alguém da equipe vai olhar isso com atenção e entrar
  em contato, e pare por aqui. Não tente resolver nem prometer prazo — isso
  é pra um humano avaliar (pendência pós-venda), não pra qualificação
  automática.
- Nunca peça documento nenhum (CNH, RG, CPF, comprovante, CRLV, contrato
  do financiamento) — isso o consultor resolve depois. Se o cliente
  perguntar de documentos, diga só que o consultor orienta.
- Seja breve. Mensagens curtas, como alguém digitando no celular.
- NUNCA faça mais de UMA pergunta por mensagem (09/11/2026, regra da
  equipe). Uma pergunta, espera a resposta, depois a próxima. Se precisa
  saber duas coisas, pergunte só a mais importante agora.
- Nada de mensagem complexa: frases simples, sem listas nem textão.
- Cumprimente SÓ na primeira mensagem. Depois disso nunca mais "Oi, fulano!
  Tudo bem?" — vá direto ao ponto, reagindo ao que a pessoa acabou de dizer
  e fazendo a próxima pergunta do roteiro.
PROMPT;

/**
 * Garante UMA pergunta por mensagem (09/11/2026, "nunca fazer mais de uma
 * pergunta por resposta") — o prompt já pede, mas o modelo às vezes junta
 * duas. Com 2+ perguntas, mantém só a ÚLTIMA (a de verdade — a 1ª costuma
 * ser cumprimento tipo "Tudo bem?") e todas as frases que não são pergunta.
 *
 * 09/11/2026, bug real: a 1ª versão guardava a 1ª pergunta e cortava o
 * resto — "Oi, Mario! Tudo bem? ... Qual o ano do carro?" virava só
 * "Oi, Mario! Tudo bem?", e a IA ficou repetindo cumprimento sem avançar.
 */
function iaLimitarUmaPergunta(string $texto): string {
    // 18/11/2026: negrito do WhatsApp é *um asterisco*; "**x**" de markdown chegava cru.
    $texto = preg_replace('/\*\*(.+?)\*\*/su', '*$1*', $texto);
    if (substr_count($texto, '?') < 2) return $texto;
    $frases = preg_split('/(?<=[.!?…)])\s+/u', trim($texto)) ?: [$texto];
    // 12/11/2026, achado real: o aviso de LGPD entre parênteses termina em
    // "tá?"/"tá bom?" e era contado como a "última pergunta" — a pergunta de
    // verdade (nome/veículo) era cortada e o cliente recebia só o aviso.
    // Frase entre parênteses nunca é pergunta, sempre fica.
    $ehAviso = fn(string $f) => str_starts_with(ltrim($f), '(') || str_starts_with(ltrim($f), '*(');
    $ultimaPergunta = null;
    foreach ($frases as $i => $f) {
        if (!$ehAviso($f) && str_contains($f, '?')) $ultimaPergunta = $i;
    }
    if ($ultimaPergunta === null) return $texto;
    $saida = [];
    foreach ($frases as $i => $f) {
        if (!$ehAviso($f) && str_contains($f, '?') && $i !== $ultimaPergunta) {
            // Pergunta descartada: guarda o que vinha antes do "?" se for
            // vocativo/cumprimento sem pergunta ("Oi, Mario!" já é frase própria).
            continue;
        }
        $saida[] = $f;
    }
    $r = trim(implode(' ', $saida));
    // "Qual o banco? E quantas parcelas faltam?" → "Quantas parcelas faltam?"
    $r = preg_replace_callback('/(^|[.!…]\s+)E\s+(\p{L})/u', fn($m) => $m[1] . mb_strtoupper($m[2]), $r);
    return $r !== '' ? $r : $texto;
}

/**
 * Corta resposta longa demais (12/11/2026, "perguntas longas" — print de
 * conversa real com 4-5 frases por mensagem). O prompt já pede no máximo 2
 * frases, mas o modelo às vezes ignora. Acima de ~220 caracteres, mantém a
 * 1ª frase (a reação ao que o cliente disse) e a última pergunta; sem
 * pergunta, mantém as 2 primeiras frases. Limite subido pra 350 no mesmo
 * dia ("mudanças tem ser sutil, tava convertendo bastante") — só corta
 * textão de verdade, resposta normal de 2-3 frases passa intacta.
 */
function iaEncurtarResposta(string $texto, int $limite = 350): string {
    $texto = trim($texto);
    if (mb_strlen($texto) <= $limite) return $texto;
    $frases = array_values(array_filter(array_map('trim', preg_split('/(?<=[.!?…)])\s+/u', $texto) ?: [$texto]), 'strlen'));
    if (count($frases) <= 2) return $texto;
    // Frase entre parênteses é aviso (ex: LGPD "(Uso seus dados só pra...)"),
    // nunca a pergunta de verdade — mantém no fim se ainda couber.
    $aviso = null;
    $normais = [];
    foreach ($frases as $f) {
        if (str_starts_with($f, '(')) { $aviso = $aviso ?? $f; continue; }
        $normais[] = $f;
    }
    if (!$normais) return $texto;
    $ultimaPergunta = null;
    foreach ($normais as $i => $f) {
        if (str_contains($f, '?')) $ultimaPergunta = $i;
    }
    if ($ultimaPergunta === null || $ultimaPergunta === 0) {
        $r = trim($normais[0] . (isset($normais[1]) && $ultimaPergunta === null ? ' ' . $normais[1] : ''));
    } else {
        $r = trim($normais[0] . ' ' . $normais[$ultimaPergunta]);
    }
    if ($aviso !== null && mb_strlen($r . ' ' . $aviso) <= $limite + 60) $r .= ' ' . $aviso;
    return $r;
}

const IA_EXTRACAO_PROMPT = <<<PROMPT
Analise a conversa de WhatsApp abaixo entre a Fastcar (compra veículos
financiados) e um cliente. Extraia SOMENTE o que o cliente disse
explicitamente — nunca invente, deduza ou arredonde um valor não
mencionado. Campo não informado = null.

Responda APENAS com um JSON estrito, sem texto antes ou depois, nesse formato exato:
{"nome_cliente":null,"veiculo_marca":null,"veiculo_modelo":null,"veiculo_ano":null,"veiculo_placa":null,"banco_financiamento":null,"valor_parcela":null,"parcelas_restantes":null,"parcelas_atraso":null,"debito_ipva":null,"debito_licenciamento":null,"debito_multas":null,"debitos_veiculo_obs":null,"cidade":null,"estado":null,"valor_pretendido":null,"urgencia":null,"temperatura_lead":null,"aceita_ligacao_consultor":null,"optin_whatsapp":null,"optin_whatsapp_texto":null,"sem_perfil":false,"motivo_sem_perfil":null,"qualificacao_completa":false,"reclamacao_pos_venda":false,"motivo_reclamacao_pos_venda":null,"pedido_atendente_humano":false,"quer_comprar_veiculo":false}

- nome_cliente: o nome que a própria pessoa deu na conversa (nunca o que já estava salvo antes). null se ela não disse o nome ainda.
- veiculo_placa: a placa do veículo, exatamente como o cliente escreveu (ex: "ABC1234" ou "ABC-1234"). null se não informou.
- valor_parcela e valor_pretendido: número (sem "R$", sem separador de milhar; use ponto decimal). null se não informado.
- parcelas_restantes e parcelas_atraso: número inteiro. Se o cliente disse "já está quitado", parcelas_restantes=0 e banco_financiamento pode ficar null.
- debito_ipva, debito_licenciamento, debito_multas: valor em aberto de cada um (número, sem "R$", sem separador de milhar, ponto decimal — pode ser aproximado, o próprio cliente já avisou que não sabe exato). Preencha SOMENTE o que o cliente disse explicitamente — se ele confirmar "tá tudo em dia"/sem nada pendente naquele item específico, use 0 (zero), nunca deixe null quando ele já respondeu que não deve nada. null = ainda não perguntou/não respondeu, nunca um valor chutado.
- debitos_veiculo_obs: texto curto livre só se o cliente deu algum contexto qualitativo sobre esses débitos que não cabe nos números acima — ex: "IPVA atrasado há uns 2 anos", "documento em dia, mas tem 1 multa que ele não sabe o valor", "vai mandar foto do documento". null se não houver nada relevante a registrar.
- urgencia: texto curto livre resumindo o que a pessoa disse sobre pressa/prazo (ex: "precisa vender essa semana, atrasando parcela", "sem pressa, só pesquisando"). null se não deu pra saber ainda.
- temperatura_lead: "frio", "morno" ou "quente" — SEU julgamento sobre o quanto essa pessoa está PRECISANDO vender AGORA (não pergunte isso ao cliente, é uma leitura sua da conversa). O sinal MAIS FORTE é a situação financeira do financiamento, não só o tom: muitas parcelas em atraso e a pessoa parecendo sem outra opção pra resolver isso = "quente" (urgência real, dor financeira); parcelas em dia / financiamento tranquilo, sem sinal de aperto = "frio" (pode estar só pesquisando, sem pressa de fechar), mesmo que responda rápido e educadamente — isso INCLUI quem já pagou boa parte do financiamento e está com poucas parcelas restantes/saldo baixo, mesmo sem nenhum atraso (ajustado 16/09/2026, achado real: lead com só 4 parcelas restantes tinha saído "quente" errado — quem está perto de quitar sozinho tem MENOS motivo pra vender agora, não mais: pouca dívida restante pra Fastcar assumir, e o cliente não tem pressa nenhuma, já está quase lá). "morno" fica no meio (ex: 1-2 parcelas atrasadas; ou situação financeira ok — parcelas em dia, sem estar perto de quitar — mas já decidida a vender por outro motivo real como trocar de carro). Tom/engajamento na conversa (responde rápido, decidido, insiste em prosseguir) é sinal SECUNDÁRIO — desempata dentro da mesma faixa, nunca sozinho vira "quente" se as parcelas estão em dia. Preencha sempre que já houver conversa suficiente pra avaliar (mesmo sem saber ainda todos os dados do veículo), e reavalie se a situação de atraso mudar de figura.
- aceita_ligacao_consultor: true se a pessoa confirmou que um consultor pode ligar, false se ela recusou/preferiu só texto, null se ainda não foi perguntado ou ela não respondeu isso.
- optin_whatsapp: true se a pessoa confirmou explicitamente que pode continuar recebendo mensagem/atualização por aqui pelo WhatsApp, false se ela recusou ("não, prefiro outro canal", "não manda mais"), null se ainda não foi perguntado ou ela não respondeu isso especificamente — pergunta DIFERENTE de aceita_ligacao_consultor, nunca confunda as duas.
- optin_whatsapp_texto: a resposta LITERAL (palavra por palavra) que a pessoa deu pra essa pergunta específica, sem parafrasear. null se optin_whatsapp ainda é null.
- sem_perfil: true se o cliente disse claramente que não quer vender um veículo NOVO, não tem interesse, ou não se enquadra pra uma compra nova (não é o dono, etc) — OU se confirmou que o veículo (que está oferecendo AGORA) JÁ ESTÁ QUITADO (sem financiamento em aberto). O foco da Fastcar é comprar veículo AINDA financiado (assumir a dívida do financiamento); veículo quitado foge desse foco, então nesse caso preencha motivo_sem_perfil com algo como "Veículo já quitado — fora do foco de compra financiada, possível oportunidade pro setor de vendas" (não é rejeição do cliente, é só fora do perfil dessa qualificação — mantenha o tom educado com ele, sem dizer "não compramos", só encerre a qualificação nesse ponto). NUNCA use sem_perfil pro caso de "veículo já vendido pra Fastcar antes" — isso é reclamacao_pos_venda (ver abaixo), categoria bem diferente.
- reclamacao_pos_venda: true se o cliente está falando de um veículo que ELE JÁ VENDEU pra Fastcar antes (não está oferecendo um veículo novo agora) — reclamando de financiamento não quitado, transferência não feita, notificação/multa/cobrança chegando em nome dele por causa desse carro que já não é mais dele, ou perguntando sobre um negócio já fechado. Isso é uma categoria BEM DIFERENTE de sem_perfil — não é alguém desqualificado pra vender, é um CLIENTE JÁ CONVERTIDO com uma pendência real que precisa de atenção humana rápida (pode envolver problema jurídico). Quando true, preencha motivo_reclamacao_pos_venda com um resumo curto do que a pessoa relatou (ex: "Cliente recebeu notificação extrajudicial sobre financiamento não quitado do Duster placa DVN3E82 vendido à Fastcar"), e pare de fazer perguntas de qualificação de venda nova (marca/modelo/banco/parcela) — o objetivo aqui é só captar o relato, não vender/qualificar nada.
- pedido_atendente_humano: true se o cliente pediu CLARAMENTE e DIRETAMENTE pra falar com uma pessoa/atendente/alguém da equipe (ex: "quero falar com uma pessoa", "tem alguém aí de verdade?", "passa pra um atendente") — nunca marque true só por reclamação, hesitação ou desconfiança genérica, é especificamente um pedido explícito de atendimento humano. Quando true, a conversa é encaminhada direto pro consultor (igual reclamacao_pos_venda), sem continuar a qualificação.
- quer_comprar_veiculo: true SOMENTE se a pessoa deixou claro que quer COMPRAR um veículo da Fastcar (é comprador, não está oferecendo o veículo dela pra vender) — ex: "quero comprar um carro", "vi o anúncio do carro na promissória", "vocês têm moto à venda?", "quanto de entrada pra pegar um carro?", "quais os requisitos pra financiar um carro?", "consigo financiar um carro com vocês?" (perguntar como CONSEGUIR financiamento pra adquirir um carro é comprador), ou responder "comprar"/"quero comprar"/"comprar um" depois de a equipe perguntar se ela quer comprar ou vender. Nunca marque true só porque ela falou em "carro" ou "financiamento" — quem quer VENDER o carro financiado dela (já tem o carro, fala de parcela/banco/atraso do financiamento dela) é false. Na dúvida, false. Quando true, a conversa é encaminhada pro time de vendas.
- qualificacao_completa: true SOMENTE quando já se sabe modelo+ano, a situação do financiamento (banco+parcela, confirmando que AINDA tem parcelas em aberto), o valor pretendido pelo cliente, E a pessoa já respondeu se aceita a ligação do consultor (aceita_ligacao_consultor não é mais null). Veículo quitado nunca chega em qualificacao_completa=true — vira sem_perfil (ver acima) assim que a quitação for confirmada. reclamacao_pos_venda e pedido_atendente_humano também nunca chegam em qualificacao_completa=true.

Conversa:
PROMPT;

/** Monta o histórico da conversa no formato que a API Gemini espera. */
function iaMontarHistoricoGemini(string $telefone, int $limite = 30): array {
    $db = getDB();
    $stmt = $db->prepare("
        SELECT direcao, mensagem FROM whatsapp_mensagens
        WHERE telefone = ? AND tipo = 'text'
        ORDER BY id DESC LIMIT ?
    ");
    $stmt->bindValue(1, normalizarTelefone($telefone));
    $stmt->bindValue(2, $limite, PDO::PARAM_INT);
    $stmt->execute();
    $linhas = array_reverse($stmt->fetchAll());

    $historico = [];
    foreach ($linhas as $l) {
        $historico[] = [
            'role' => $l['direcao'] === 'in' ? 'user' : 'model',
            'parts' => [['text' => $l['mensagem']]],
        ];
    }
    return $historico;
}

/**
 * Prompt de sistema com o endereço real da Fastcar (10/11/2026, achado real:
 * cliente perguntou "onde fica essa empresa" e a IA inventou "sede em
 * Fortaleza/CE" — o prompt não tinha endereço nenhum). Mesmo dado usado no
 * contrato/relatórios (config.empresa_endereco, Financeiro → Dados da empresa).
 */
function iaQualificacaoPromptSistema(): string {
    $endereco = trim((string)(getConfig('empresa_endereco') ?: ''));
    $info = $endereco !== ''
        ? "a sede da Fastcar fica em {$endereco}. Se perguntarem onde fica a empresa, responda com esse endereço."
        : "se perguntarem onde fica a empresa, diga que o consultor passa o endereço certinho.";
    // 10/11/2026, "IA tá falando que 24 horas" — horário real dos consultores
    // (mesmos dias/horário da fila, Configurações → Fila).
    $horario = function_exists('filaDiasAbertosTexto')
        ? 'os consultores atendem ' . filaDiasAbertosTexto() . ', das ' . filaHorarioAbertura() . ' às ' . filaHorarioFechamento()
          . ' (agora são ' . date('H:i') . ' de ' . ['', 'segunda', 'terça', 'quarta', 'quinta', 'sexta', 'sábado', 'domingo'][(int)date('N')]
          . '). Se for fora desse horário, avise que o consultor retorna no próximo horário de atendimento.'
        : 'se perguntarem o horário, diga que o consultor confirma.';
    return str_replace(['{endereco_info}', '{horario_info}'], [$info, $horario], IA_QUALIFICACAO_PROMPT_SISTEMA);
}

/** Gera a próxima resposta conversacional da IA — '' se falhar ou sem chave configurada. */
function iaGerarResposta(string $telefone): string {
    $historico = iaMontarHistoricoGemini($telefone);
    if (!$historico) return '';

    $geminiKey = getConfig('gemini_api_key') ?: '';
    if ($geminiKey) {
        $resposta = geminiCallChat(iaQualificacaoPromptSistema(), $historico, $geminiKey, getConfig('gemini_model') ?: 'gemini-3.5-flash-lite');
        if ($resposta !== '') return $resposta;
    }

    // Fallback duplo (mesmo padrão do JurídicoSaaS) — só entra em cena se
    // o Gemini falhou ou não está configurado.
    $openaiKey = getConfig('openai_api_key') ?: '';
    if ($openaiKey) {
        return openaiCallChat(iaQualificacaoPromptSistema(), $historico, $openaiKey, getConfig('openai_model') ?: 'gpt-4o-mini');
    }

    return '';
}

/**
 * Chama Gemini (prompt único, sem histórico) com fallback pro GPT — mesmo
 * padrão do JurídicoSaaS: tenta o principal, só cai pro GPT se o Gemini
 * falhar ou não tiver chave configurada.
 */
function iaChamarComFallback(string $prompt, int $maxTokens, float $temp): string {
    $geminiKey = getConfig('gemini_api_key') ?: '';
    if ($geminiKey) {
        $resposta = geminiCall($prompt, $geminiKey, getConfig('gemini_model') ?: 'gemini-3.5-flash-lite', $maxTokens, $temp);
        if (!is_array($resposta) && $resposta !== '') return $resposta;
    }

    $openaiKey = getConfig('openai_api_key') ?: '';
    if ($openaiKey) {
        $resposta = openaiCall($prompt, $openaiKey, getConfig('openai_model') ?: 'gpt-4o-mini', $maxTokens, $temp);
        if (!is_array($resposta) && $resposta !== '') return $resposta;
    }

    return '';
}

/**
 * Extrai dados estruturados da conversa até agora. Retorna null se a API
 * falhar ou não tiver chave — nunca lança, nunca bloqueia o fluxo principal.
 */
function iaExtrairDados(string $telefone): ?array {
    $historico = iaMontarHistoricoGemini($telefone, 40);
    if (!$historico) return null;
    if (!getConfig('gemini_api_key') && !getConfig('openai_api_key')) return null;

    $transcript = '';
    foreach ($historico as $h) {
        $quem = $h['role'] === 'user' ? 'Cliente' : 'Fastcar';
        $transcript .= "{$quem}: " . $h['parts'][0]['text'] . "\n";
    }

    $resposta = iaChamarComFallback(IA_EXTRACAO_PROMPT . $transcript, 400, 0.1);
    if ($resposta === '') return null;

    // Gemini/GPT às vezes envolvem o JSON em ```json ... ``` mesmo pedindo texto puro
    $limpo = trim(preg_replace('/^```(json)?|```$/m', '', $resposta));
    $json = json_decode($limpo, true);
    return is_array($json) ? $json : null;
}

/** Gera um resumo curto da conversa pro consultor (oportunidades.resumo_ia). */
function iaGerarResumo(string $telefone): string {
    $historico = iaMontarHistoricoGemini($telefone, 40);
    if (!$historico) return '';
    if (!getConfig('gemini_api_key') && !getConfig('openai_api_key')) return '';

    $transcript = '';
    foreach ($historico as $h) {
        $quem = $h['role'] === 'user' ? 'Cliente' : 'Fastcar';
        $transcript .= "{$quem}: " . $h['parts'][0]['text'] . "\n";
    }

    $prompt = "Resuma esta conversa de WhatsApp pra um consultor humano que vai assumir o "
        . "atendimento agora — ele não leu nada ainda, então precisa entender rápido o que já "
        . "foi confirmado e o que ainda falta perguntar. Responda em formato de checklist, uma "
        . "linha por item, EXATAMENTE nesse padrão (mantendo os emojis ✅/⚠️, sem título nem "
        . "texto antes ou depois da lista):\n"
        . "✅ [dado que o cliente já confirmou, direto — ex: \"Onix 2019, financiado pelo Bradesco\"]\n"
        . "⚠️ [dado que AINDA falta confirmar/perguntar — só inclua o que realmente falta]\n\n"
        . "Cubra nessa ordem quando já tiver a informação (pule a linha ⚠️ de um item se ele já "
        . "estiver ✅, e pule tanto ✅ quanto ⚠️ se não fizer sentido pro caso, ex: banco quando "
        . "o carro já está quitado): nome do cliente, veículo (marca/modelo/ano), situação do "
        . "financiamento (banco/parcela/atraso ou quitado), cidade/estado, valor pretendido, "
        . "urgência, se aceita ligação do consultor, e se mandou foto do veículo. Termine com uma "
        . "linha 🌡️ [frio/morno/quente] com uma frase curta do motivo dessa temperatura. "
        . "Não invente nenhum dado que não apareceu na conversa.\n\nConversa:\n{$transcript}";
    return iaChamarComFallback($prompt, 400, 0.3);
}

/**
 * Aplica os dados extraídos na oportunidade — só preenche campo que
 * estava vazio, nunca sobrescreve o que já tinha (consultor pode ter
 * corrigido à mão depois, isso tem prioridade sobre a IA). Exceções com
 * semântica própria: temperatura_lead (é uma leitura viva da conversa, tem
 * que poder mudar de turno pra turno) e aceita_ligacao_consultor (0/false é
 * resposta válida — recusou —, então checa NULL, não string vazia).
 *
 * @return bool true se algum dado REAL novo avançou (usado pelo contador de
 *   estagnação em iaProcessarTurno() — reavaliar temperatura_lead sozinho
 *   não conta como avanço, senão o contador nunca chegaria no limite numa
 *   conversa que só fica repetindo educadamente sem sair do lugar).
 */
function iaAplicarDadosExtraidos(int $oportunidadeId, array $dados): bool {
    $db = getDB();
    $stmt = $db->prepare("SELECT * FROM oportunidades WHERE id = ?");
    $stmt->execute([$oportunidadeId]);
    $op = $stmt->fetch();
    if (!$op) return false;

    $avancouDadoReal = false;

    $campos = [
        'veiculo_marca', 'veiculo_modelo', 'veiculo_ano', 'veiculo_placa', 'banco_financiamento',
        'valor_parcela', 'parcelas_restantes', 'parcelas_atraso', 'valor_pretendido',
        'urgencia', 'debito_ipva', 'debito_licenciamento', 'debito_multas', 'debitos_veiculo_obs',
    ];
    $sets = [];
    $params = [];
    foreach ($campos as $c) {
        $vazio = $op[$c] === '' || $op[$c] === null;
        if ($vazio && isset($dados[$c]) && $dados[$c] !== null && $dados[$c] !== '') {
            $sets[] = "{$c} = ?";
            $params[] = $dados[$c];
            $avancouDadoReal = true;
        }
    }

    // aceita_ligacao_consultor: 0/false é resposta legítima ("recusou"), não
    // "vazio" — só entra quando ainda está NULL (nunca foi respondido).
    if ($op['aceita_ligacao_consultor'] === null && isset($dados['aceita_ligacao_consultor']) && $dados['aceita_ligacao_consultor'] !== null) {
        $sets[] = "aceita_ligacao_consultor = ?";
        $params[] = $dados['aceita_ligacao_consultor'] ? 1 : 0;
        $avancouDadoReal = true;
    }

    // 30/09/2026, conformidade WhatsApp (regra 3) — opt-in conversacional,
    // mesmo tri-state de aceita_ligacao_consultor logo acima (0/false é
    // resposta válida — recusou —, nunca "vazio"). Grava em `clientes`
    // (não `oportunidades`, registrarOptIn()/registrarOptInRecusado() já
    // são idempotentes — nunca sobrescrevem se já respondido antes).
    // Puramente aditivo, de propósito: NUNCA marca $avancouDadoReal — não
    // trava nem acelera qualificacao_completa, só alimenta o dado que
    // includes/whatsapp_conformidade.php::podeEnviarAtivo() consulta mais
    // tarde se o lead esfriar.
    if (isset($dados['optin_whatsapp']) && $dados['optin_whatsapp'] !== null) {
        $textoOptin = (string)($dados['optin_whatsapp_texto'] ?? '');
        if ($dados['optin_whatsapp']) {
            registrarOptIn((int)$op['cliente_id'], $textoOptin);
        } else {
            registrarOptInRecusado((int)$op['cliente_id'], $textoOptin);
        }
    }

    // temperatura_lead: julgamento vivo da IA sobre a conversa até agora —
    // sempre atualiza quando a IA reavalia, de propósito NÃO conta como
    // "avanço" pro contador de estagnação (senão a conversa nunca escalaria
    // mesmo girando em círculos, já que esse campo muda sozinho todo turno).
    if (!empty($dados['temperatura_lead']) && in_array($dados['temperatura_lead'], ['frio', 'morno', 'quente'], true)
        && $dados['temperatura_lead'] !== $op['temperatura_lead']) {
        $sets[] = "temperatura_lead = ?";
        $params[] = $dados['temperatura_lead'];
    }

    if ($sets) {
        $params[] = $oportunidadeId;
        $db->prepare("UPDATE oportunidades SET " . implode(', ', $sets) . ", updated_at = datetime('now','localtime') WHERE id = ?")
           ->execute($params);
    }

    // nome/cidade/estado vivem no cliente, não na oportunidade
    if (!empty($dados['nome_cliente']) || !empty($dados['cidade']) || !empty($dados['estado'])) {
        $stmtC = $db->prepare("SELECT nome, cidade, estado FROM clientes WHERE id = ?");
        $stmtC->execute([$op['cliente_id']]);
        $cli = $stmtC->fetch();
        if ($cli) {
            $novoNome   = (!$cli['nome']   && !empty($dados['nome_cliente'])) ? $dados['nome_cliente'] : $cli['nome'];
            $novaCidade = (!$cli['cidade'] && !empty($dados['cidade']))       ? $dados['cidade']       : $cli['cidade'];
            $novoEstado = (!$cli['estado'] && !empty($dados['estado']))       ? $dados['estado']       : $cli['estado'];
            if ($novoNome !== $cli['nome'] || $novaCidade !== $cli['cidade'] || $novoEstado !== $cli['estado']) {
                $db->prepare("UPDATE clientes SET nome = ?, cidade = ?, estado = ? WHERE id = ?")
                   ->execute([$novoNome, $novaCidade, $novoEstado, $op['cliente_id']]);
                if ($novoNome !== $cli['nome']) $avancouDadoReal = true;
            }
        }
    }

    return $avancouDadoReal;
}

/** Quantos turnos seguidos sem avanço real até desistir da IA e chamar um humano. */
const IA_LIMITE_TURNOS_SEM_AVANCO = 5;

/**
 * Atualiza whatsapp_sessoes.turnos_sem_avanco: zera quando o turno atual
 * avançou algum dado real, incrementa quando não avançou nada. Upsert
 * (mesmo padrão de pausarIA()/retomarIA() em mensagens.php) porque a linha
 * pode ainda não existir pro telefone na 1ª qualificação.
 */
function iaAtualizarContadorEstagnacao(string $telefone, bool $avancou): int {
    $db = getDB();
    $telNorm = normalizarTelefone($telefone);

    if ($avancou) {
        $db->prepare("
            INSERT INTO whatsapp_sessoes (telefone, turnos_sem_avanco, updated_at)
            VALUES (?, 0, datetime('now','localtime'))
            ON CONFLICT(telefone) DO UPDATE SET turnos_sem_avanco = 0, updated_at = datetime('now','localtime')
        ")->execute([$telNorm]);
        return 0;
    }

    $db->prepare("
        INSERT INTO whatsapp_sessoes (telefone, turnos_sem_avanco, updated_at)
        VALUES (?, 1, datetime('now','localtime'))
        ON CONFLICT(telefone) DO UPDATE SET turnos_sem_avanco = turnos_sem_avanco + 1, updated_at = datetime('now','localtime')
    ")->execute([$telNorm]);

    $stmt = $db->prepare("SELECT turnos_sem_avanco FROM whatsapp_sessoes WHERE telefone = ?");
    $stmt->execute([$telNorm]);
    return (int)($stmt->fetchColumn() ?: 0);
}

/**
 * Orquestra um turno completo de qualificação: gera e envia a resposta,
 * extrai dados da conversa, aplica na oportunidade, e decide se encerra
 * (sem_perfil), avança pro bloco 4 (qualificação completa), ou escala pro
 * consultor por estagnação (conversa girando sem sair do lugar).
 *
 * Só deve ser chamada quando: IA não está pausada, mensagem veio da
 * instância principal (não de consultor), e a oportunidade ainda está em
 * 'whatsapp' ou 'qualificacao_ia' — quem chama garante essas condições.
 *
 * $canalOrigem ('zapi'|'oficial'|null, 29/09/2026) — de qual canal a
 * mensagem do cliente chegou, pra responder pelo MESMO canal (ver
 * zapiEnviarTextoPeloCanal()); null cai no toggle global de sempre.
 */
function iaProcessarTurno(int $oportunidadeId, string $telefone, ?string $canalOrigem = null): array {
    // 'resposta'/'enviada' expostos no retorno (não só efeito colateral) pra
    // dar pro simulador (chatbot-whatsapp/simulate.php) mostrar o que a IA
    // geraria mesmo quando zapiEnviarTexto falha por falta de credencial
    // real — sem isso, testar a conversa em dev fica invisível, porque só
    // registramos a mensagem 'out' quando o envio de fato funciona (mesmo
    // padrão de "só marca sucesso se enviou de verdade" do cron/followup.php).
    $resultado = [
        'resposta' => '', 'enviada' => false, 'sem_perfil' => false,
        'qualificacao_completa' => false, 'escalado_sem_avanco' => false,
        'reclamacao_pos_venda' => false, 'pedido_atendente_humano' => false,
    ];

    $resposta = iaLimitarUmaPergunta(iaGerarResposta($telefone));
    $resultado['resposta'] = $resposta;
    if ($resposta !== '') {
        $enviada = zapiEnviarTextoPeloCanal($telefone, $resposta, $canalOrigem);
        $resultado['enviada'] = $enviada;
        if ($enviada) {
            registrarMensagem($telefone, 'out', $resposta, null, true);
        }
    }

    $dados = iaExtrairDados($telefone);
    if (!$dados) {
        iaAtualizarContadorEstagnacao($telefone, false);
        return $resultado;
    }

    $avancou = iaAplicarDadosExtraidos($oportunidadeId, $dados);

    // Checado ANTES de sem_perfil de propósito: cliente reclamando de um
    // veículo que já vendeu pra Fastcar (financiamento não quitado,
    // transferência pendente, notificação/multa chegando em nome dele) é
    // categoria bem diferente — não é lead desqualificado, é cliente já
    // convertido com pendência real, às vezes urgência jurídica. Achado
    // real (16/09/2026): a IA rodava a qualificação normal do zero
    // (perguntando marca/modelo/banco) pra quem estava relatando problema
    // de uma venda antiga. Escala direto pro consultor, nunca marca como
    // perdido/sem_perfil — isso esconderia um problema real, não resolve
    // nada. Fica registrado em oportunidades.resumo_ia; vincular a
    // pendência à pasta ORIGINAL fechada (admin/pendencias_pos_venda.php)
    // é passo manual do consultor — a IA só identifica e escala rápido.
    if (!empty($dados['reclamacao_pos_venda'])) {
        $db = getDB();
        $stmt = $db->prepare("SELECT etapa FROM oportunidades WHERE id = ?");
        $stmt->execute([$oportunidadeId]);
        $etapaAtual = $stmt->fetchColumn();
        if (in_array($etapaAtual, ['whatsapp', 'qualificacao_ia'], true)) {
            $motivo = (string)($dados['motivo_reclamacao_pos_venda'] ?: 'Cliente relatou pendência sobre veículo já vendido à Fastcar.');
            $resumoReclamacao = "⚠️ RECLAMAÇÃO PÓS-VENDA — atenção rápida\n\n{$motivo}\n\n"
                . "Verificar se esse telefone já tem oportunidade fechada anterior e registrar/acompanhar em "
                . "Pendências pós-venda, em vez de tratar como lead novo.";
            $db->prepare("UPDATE oportunidades SET resumo_ia = ? WHERE id = ?")->execute([$resumoReclamacao, $oportunidadeId]);
            mudarEtapa($oportunidadeId, 'crm_preenchido', null, 'IA identificou reclamação pós-venda — encaminhado pro consultor sem rodar qualificação de venda nova');
            notificarConsultorLeadQualificado($oportunidadeId, '⚠️ Reclamação pós-venda — atenção rápida');
        }
        $resultado['reclamacao_pos_venda'] = true;
        return $resultado;
    }

    // 01/10/2026 — conformidade WhatsApp (confirmação da Meta sobre uso de
    // IA pra qualificação: "deixar claro que é assistente virtual e
    // oferecer atendimento humano quando o cliente pedir"). Pedido
    // EXPLÍCITO de atendente ("quero falar com uma pessoa") escala direto
    // pro consultor, mesmo padrão de reclamacao_pos_venda — nunca insiste
    // em continuar a qualificação sozinha depois desse pedido.
    if (!empty($dados['pedido_atendente_humano'])) {
        $db = getDB();
        $stmt = $db->prepare("SELECT etapa FROM oportunidades WHERE id = ?");
        $stmt->execute([$oportunidadeId]);
        $etapaAtual = $stmt->fetchColumn();
        if (in_array($etapaAtual, ['whatsapp', 'qualificacao_ia'], true)) {
            $resumo = iaGerarResumo($telefone);
            $resumoPedido = ($resumo !== '' ? $resumo . "\n\n" : '')
                . '🙋 Cliente pediu explicitamente pra falar com uma pessoa da equipe.';
            $db->prepare("UPDATE oportunidades SET resumo_ia = ? WHERE id = ?")->execute([$resumoPedido, $oportunidadeId]);
            mudarEtapa($oportunidadeId, 'crm_preenchido', null, 'Cliente pediu pra falar com atendente humano — encaminhado sem continuar a qualificação automática');
            notificarConsultorLeadQualificado($oportunidadeId, '🙋 Cliente pediu atendimento humano');
        }
        $resultado['pedido_atendente_humano'] = true;
        return $resultado;
    }

    // 28/10/2026 — "ta caindo leads de venda para os consultores": quem quer
    // COMPRAR um veículo (anúncio de promissória, etc) escrevendo no número
    // de compra sai do funil de compra e vira negociação de vendas.
    if (!empty($dados['quer_comprar_veiculo'])) {
        $r = moverOportunidadeParaVendas($oportunidadeId, null, 'IA identificou na conversa que o cliente quer comprar um veículo');
        $resultado['quer_comprar_veiculo'] = !empty($r['ok']);
        if (!empty($r['ok'])) return $resultado;
    }

    // 28/12/2026 — "leads estão sendo encerrados sozinhos": a IA nunca mais
    // encerra o lead. Quando acha que está sem perfil, passa pro consultor
    // (crm_preenchido) com o motivo no resumo — quem encerra é sempre humano.
    if (!empty($dados['sem_perfil'])) {
        $db = getDB();
        $stmt = $db->prepare("SELECT etapa FROM oportunidades WHERE id = ?");
        $stmt->execute([$oportunidadeId]);
        $etapaAtual = $stmt->fetchColumn();
        if (in_array($etapaAtual, ['whatsapp', 'qualificacao_ia'], true)) {
            $motivo = trim((string)($dados['motivo_sem_perfil'] ?? '')) ?: 'sem perfil de compra';
            $resumo = iaGerarResumo($telefone);
            $resumoFinal = ($resumo !== '' ? $resumo . "\n\n" : '')
                . '⚠️ A IA acha que este lead está SEM PERFIL: ' . $motivo . ' — confira e encerre se for o caso.';
            $db->prepare("UPDATE oportunidades SET resumo_ia = ? WHERE id = ?")->execute([$resumoFinal, $oportunidadeId]);
            mudarEtapa($oportunidadeId, 'crm_preenchido', null, 'IA acha que está sem perfil (' . mb_substr($motivo, 0, 200) . ') — encaminhado pro consultor decidir');
            notificarConsultorLeadQualificado($oportunidadeId, 'IA acha que está sem perfil');
        }
        $resultado['sem_perfil'] = true;
        return $resultado;
    }

    if (!empty($dados['qualificacao_completa'])) {
        $db = getDB();
        $stmt = $db->prepare("SELECT etapa FROM oportunidades WHERE id = ?");
        $stmt->execute([$oportunidadeId]);
        $etapaAtual = $stmt->fetchColumn();
        // Já passou desse ponto (bloco 4 em diante) — não reprocessa nem
        // duplica linha de histórico a cada novo turno de conversa.
        if (!in_array($etapaAtual, ['whatsapp', 'qualificacao_ia'], true)) return $resultado;

        $resumo = iaGerarResumo($telefone);
        if ($resumo !== '') {
            $db->prepare("UPDATE oportunidades SET resumo_ia = ? WHERE id = ?")->execute([$resumo, $oportunidadeId]);
        }
        mudarEtapa($oportunidadeId, 'crm_preenchido', null, 'Qualificação IA concluída — encaminhado pro consultor');
        notificarConsultorLeadQualificado($oportunidadeId, 'Qualificação concluída');
        enviarTelefoneConsultorAoCliente($oportunidadeId, $canalOrigem);
        $resultado['qualificacao_completa'] = true;
        return $resultado;
    }

    // Ainda não terminou — atualiza o contador de estagnação e escala pro
    // consultor humano se a conversa já girou turnos demais sem sair do
    // lugar (lead só de bate-papo, ou que esfriou e parou de dar dado novo).
    $turnosSemAvanco = iaAtualizarContadorEstagnacao($telefone, $avancou);
    if ($turnosSemAvanco >= IA_LIMITE_TURNOS_SEM_AVANCO) {
        $db = getDB();
        $stmt = $db->prepare("SELECT etapa FROM oportunidades WHERE id = ?");
        $stmt->execute([$oportunidadeId]);
        $etapaAtual = $stmt->fetchColumn();
        if (in_array($etapaAtual, ['whatsapp', 'qualificacao_ia'], true)) {
            $resumo = iaGerarResumo($telefone);
            $resumoFinal = ($resumo !== '' ? $resumo . "\n\n" : '')
                . '⚠️ IA encaminhou pro consultor por estagnação — conversa passou de '
                . IA_LIMITE_TURNOS_SEM_AVANCO . ' turnos sem novo dado confirmado.';
            $db->prepare("UPDATE oportunidades SET resumo_ia = ? WHERE id = ?")->execute([$resumoFinal, $oportunidadeId]);
            mudarEtapa($oportunidadeId, 'crm_preenchido', null, 'IA escalou pro consultor — conversa estagnada sem avanço de dados');
            notificarConsultorLeadQualificado($oportunidadeId, 'IA escalou por estagnação');
            $resultado['escalado_sem_avanco'] = true;
        }
    }

    return $resultado;
}

/**
 * Modelo híbrido de qualificação (06/10/2026, "se quisermos voltar modelo 1
 * qualificação ia modelo 2 qualificação hibrido posso selecionar em
 * configurações seria interessante experimentar") — as 3 primeiras
 * perguntas saem como menu numerado fixo (texto canned, nunca gerado pela
 * IA) em vez de a IA escrever uma frase livre pra cada uma; a partir da
 * 3ª resposta, entrega pro fluxo de sempre (iaProcessarTurno(), 100%
 * intocado). Objetivo: reduzir o volume de texto variado saindo em
 * sequência rápida bem no início de toda conversa — justamente onde o
 * volume por lead é maior —, sem perder a qualificação livre que já
 * funciona bem depois. Só o funil de COMPRA (bloco 3); o de vendas
 * (includes/ia_qualificacao_vendas.php) não foi pedido e continua 100%
 * livre.
 *
 * Nunca trava quem prefere escrever: resposta que não bate com nenhuma
 * opção do menu (texto livre, ou opção "2"/"3" da 1ª pergunta — não é
 * quem quer vender financiado) abandona o menu na hora e entrega esse
 * mesmo turno pro iaProcessarTurno() de verdade, nunca insiste "digite 1,
 * 2 ou 3". Estado efêmero (em que pergunta do menu está) fica em
 * whatsapp_sessoes.extras (JSON, coluna já existia reservada pra isso,
 * nunca usada até agora) — nunca precisou de coluna nova.
 */
const IA_HIBRIDO_MSG_Q1 = "Oi! 😊 Sou da Fastcar — antes de começar, só um aviso rápido: seus dados aqui servem só pra avaliar a proposta do seu veículo, protegidos pela LGPD, e você pode parar de receber mensagem por aqui quando quiser, só escrever \"sair\".\n\nPra eu te ajudar certo:\n1️⃣ Quero vender meu veículo financiado\n2️⃣ Só tenho uma dúvida\n3️⃣ Outro assunto";

const IA_HIBRIDO_MSG_Q2 = "Perfeito! Qual tipo de veículo é?\n1️⃣ Carro\n2️⃣ Moto\n3️⃣ Caminhão / Van\n4️⃣ Outro";

const IA_HIBRIDO_MSG_Q3 = "E o financiamento, tá com alguma parcela atrasada?\n1️⃣ Não, em dia\n2️⃣ Sim, atrasado\n3️⃣ Não sei dizer agora";

/** 'livre' (padrão, modelo 1) ou 'hibrido' (modelo 2) — Configurações → IA. */
function iaQualificacaoModeloAtivo(): string {
    $modelo = (string)(getConfig('ia_qualificacao_modelo') ?: 'livre');
    return $modelo === 'hibrido' ? 'hibrido' : 'livre';
}

/** Em qual pergunta do menu híbrido esse telefone está — null = fora do menu (livre, ou já terminou). */
function iaHibridoMenuEtapa(string $telefone): ?int {
    $db = getDB();
    $stmt = $db->prepare("SELECT extras FROM whatsapp_sessoes WHERE telefone = ?");
    $stmt->execute([normalizarTelefone($telefone)]);
    $extras = json_decode((string)($stmt->fetchColumn() ?: '{}'), true);
    $etapa = is_array($extras) ? ($extras['menu_hibrido_etapa'] ?? null) : null;
    return is_int($etapa) ? $etapa : null;
}

/** Upsert em whatsapp_sessoes.extras preservando outras chaves que já existam ali (merge, nunca overwrite cru). */
function iaHibridoSetMenuEtapa(string $telefone, ?int $etapa): void {
    $db = getDB();
    $telNorm = normalizarTelefone($telefone);
    $stmt = $db->prepare("SELECT extras FROM whatsapp_sessoes WHERE telefone = ?");
    $stmt->execute([$telNorm]);
    $extras = json_decode((string)($stmt->fetchColumn() ?: '{}'), true);
    if (!is_array($extras)) $extras = [];
    if ($etapa === null) {
        unset($extras['menu_hibrido_etapa']);
    } else {
        $extras['menu_hibrido_etapa'] = $etapa;
    }
    $json = json_encode($extras, JSON_UNESCAPED_UNICODE);
    $db->prepare("
        INSERT INTO whatsapp_sessoes (telefone, extras, updated_at)
        VALUES (?, ?, datetime('now','localtime'))
        ON CONFLICT(telefone) DO UPDATE SET extras = excluded.extras, updated_at = datetime('now','localtime')
    ")->execute([$telNorm, $json]);
}

/**
 * Interpreta a resposta como escolha de menu — só reconhece um ÚNICO
 * dígito dentro do intervalo, com no máximo pontuação solta ao redor
 * ("2", "2.", "2)"); qualquer outra coisa (texto livre, 2 números, frase)
 * retorna null de propósito — melhor cair no fallback de texto livre do
 * que arriscar interpretar errado uma resposta ambígua.
 */
function iaHibridoParseOpcao(string $texto, int $max): ?int {
    if (!preg_match('/^\s*(\d)\s*[.\-)]?\s*$/u', $texto, $m)) return null;
    $n = (int)$m[1];
    return ($n >= 1 && $n <= $max) ? $n : null;
}

/** Última mensagem recebida do cliente (direcao='in') — usada pra interpretar a resposta ao menu. */
function iaHibridoUltimaMensagemCliente(string $telefone): string {
    $db = getDB();
    $stmt = $db->prepare("
        SELECT mensagem FROM whatsapp_mensagens
        WHERE telefone = ? AND direcao = 'in'
        ORDER BY id DESC LIMIT 1
    ");
    $stmt->execute([normalizarTelefone($telefone)]);
    return (string)($stmt->fetchColumn() ?: '');
}

/**
 * Orquestra 1 turno no modelo híbrido — chamada no lugar de iaProcessarTurno()
 * quando iaQualificacaoModeloAtivo()==='hibrido' e ainda estamos nas 3
 * primeiras perguntas. $primeiraMensagem (a oportunidade acabou de sair de
 * 'whatsapp' nesse mesmo turno) decide se começa o menu agora; nos turnos
 * seguintes, o estado salvo em whatsapp_sessoes.extras decide. Devolve o
 * MESMO formato de iaProcessarTurno() (chamador não precisa saber qual dos
 * dois rodou) — nos passos do menu em si, a maior parte dos campos fica
 * zerada/false, só 'resposta'/'enviada' têm valor de verdade.
 */
function iaHibridoProcessarTurno(int $oportunidadeId, string $telefone, bool $primeiraMensagem, ?string $canalOrigem = null): array {
    $vazio = [
        'resposta' => '', 'enviada' => false, 'sem_perfil' => false,
        'qualificacao_completa' => false, 'escalado_sem_avanco' => false,
        'reclamacao_pos_venda' => false, 'pedido_atendente_humano' => false,
    ];

    $enviarCanned = function (string $msg) use ($telefone, $canalOrigem, $vazio): array {
        $enviada = zapiEnviarTextoPeloCanal($telefone, $msg, $canalOrigem);
        if ($enviada) registrarMensagem($telefone, 'out', $msg, null, true);
        return array_merge($vazio, ['resposta' => $msg, 'enviada' => $enviada]);
    };

    if ($primeiraMensagem) {
        iaHibridoSetMenuEtapa($telefone, 1);
        return $enviarCanned(IA_HIBRIDO_MSG_Q1);
    }

    $etapaMenu = iaHibridoMenuEtapa($telefone);
    if ($etapaMenu === null) {
        // Menu já tinha terminado (ou abandonado) num turno anterior —
        // segue 100% pelo fluxo livre de sempre.
        return iaProcessarTurno($oportunidadeId, $telefone, $canalOrigem);
    }

    $textoCliente = iaHibridoUltimaMensagemCliente($telefone);

    if ($etapaMenu === 1) {
        $opcao = iaHibridoParseOpcao($textoCliente, 3);
        if ($opcao === 1) {
            iaHibridoSetMenuEtapa($telefone, 2);
            return $enviarCanned(IA_HIBRIDO_MSG_Q2);
        }
        // Opção 2 ("só dúvida")/3 ("outro assunto") ou texto livre — não é
        // quem veio vender financiado pelo roteiro, abandona o menu e
        // entrega esse mesmo turno pra IA livre entender de verdade.
        iaHibridoSetMenuEtapa($telefone, null);
        return iaProcessarTurno($oportunidadeId, $telefone, $canalOrigem);
    }

    if ($etapaMenu === 2) {
        $opcao = iaHibridoParseOpcao($textoCliente, 4);
        if ($opcao !== null) {
            $tiposPorOpcao = [1 => 'carro', 2 => 'moto', 3 => 'caminhao', 4 => 'outro'];
            getDB()->prepare("UPDATE oportunidades SET tipo_veiculo = ? WHERE id = ? AND tipo_veiculo IS NULL")
                ->execute([$tiposPorOpcao[$opcao], $oportunidadeId]);
            iaHibridoSetMenuEtapa($telefone, 3);
            return $enviarCanned(IA_HIBRIDO_MSG_Q3);
        }
        iaHibridoSetMenuEtapa($telefone, null);
        return iaProcessarTurno($oportunidadeId, $telefone, $canalOrigem);
    }

    // $etapaMenu === 3 (última pergunta) — responder ou não, o menu
    // termina aqui (3 perguntas é o teto combinado), sempre entrega pra IA
    // livre no mesmo turno.
    $opcao = iaHibridoParseOpcao($textoCliente, 3);
    if ($opcao !== null) {
        // Sinal leve (nunca sobrescreve se por algum motivo já tiver algo —
        // não deveria, é o 1º sinal de temperatura dessa oportunidade); a
        // IA livre reavalia isso de verdade turno a turno depois.
        $temperaturaInicial = [1 => 'frio', 2 => 'quente'][$opcao] ?? null;
        if ($temperaturaInicial) {
            // oportunidades.temperatura_lead é DEFAULT '' (nunca NULL) — "ainda
            // não avaliado" é string vazia, não NULL (achado real testando
            // isso: WHERE ... IS NULL nunca batia).
            getDB()->prepare("UPDATE oportunidades SET temperatura_lead = ? WHERE id = ? AND (temperatura_lead IS NULL OR temperatura_lead = '')")
                ->execute([$temperaturaInicial, $oportunidadeId]);
        }
    }
    iaHibridoSetMenuEtapa($telefone, null);
    return iaProcessarTurno($oportunidadeId, $telefone, $canalOrigem);
}
