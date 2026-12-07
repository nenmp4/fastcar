<?php
/**
 * Conexão SQLite — padrão reaproveitado do JurídicoSaaS.
 * PRAGMA busy_timeout é obrigatório aqui: evita "database is locked"
 * quando o webhook do WhatsApp (alta concorrência) escreve ao mesmo tempo
 * que um cron ou uma request do admin. Ver histórico de bugs desse tipo
 * documentado no CLAUDE.md do projeto irmão (iabadvocaciaboutique).
 *
 * 19/09/2026 — subido de 5000 pra 15000ms ("temos arrumar isso essa
 * disputa pelo bd", achado direto em admin/saude.php: "database is
 * locked" continuava aparecendo mesmo depois do webhook já ter try/catch
 * pra não derrubar cru — ver handler global logo abaixo). O SQLite já
 * espera automaticamente até esse tempo antes de desistir e lançar o
 * erro; 5s era curto demais pra uma rajada real de escrita concorrente
 * (webhook + cron + admin todos gravando quase junto), 15s dá bem mais
 * margem pra terminar sem precisar falhar, sem mudar nada mais no
 * comportamento (só espera mais antes de desistir de verdade).
 */

define('DB_PATH', dirname(__DIR__) . '/database/fastcar.db');

// Garante um error_log que o próprio app controla e consegue ler de volta
// (admin/saude.php, seção "Erros recentes") — sem isso, o check depende de
// php.ini/pool do PHP-FPM da VPS já vir com error_log configurado, o que
// não é garantido (achado real: "Info — error_log do PHP não
// configurado/legível" em produção mesmo com o sistema funcionando normal).
// ini_set() só tem efeito quando error_log não está travado por
// php_admin_value no pool do PHP-FPM (hosting gerenciado costuma travar) —
// se estiver travado, essa chamada não faz nada e o check em saude.php
// continua refletindo o error_log real da VPS, nunca conflita com ele.
// Mesmo padrão de storage/logs/*.log usado no resto do projeto (webhook,
// deploy, mídia do WhatsApp etc).
$errorLogDir = dirname(__DIR__) . '/storage/logs';
if (!is_dir($errorLogDir)) @mkdir($errorLogDir, 0755, true);
ini_set('log_errors', '1');
ini_set('error_log', $errorLogDir . '/php_errors.log');

// Handler global de exceção/erro fatal não capturada (19/09/2026, "temos
// arrumar isso essa disputa pelo bd") — achado real em admin/saude.php:
// "database is locked" (PDOException de SQLITE_BUSY) aparecia repetido
// como "PHP Fatal error: Uncaught..." bem DEPOIS do fix de 18/09/2026 que
// já tinha colocado try/catch ao redor do processamento do webhook do
// WhatsApp — a causa real é que `mudarEtapa()`/`mudarEtapaVenda()` (as
// funções centrais que gravam etapa+histórico, chamadas de vários lugares
// — ver CLAUDE.md regra #6) são chamadas SEM try/catch em vários pontos
// que não são o webhook, principalmente os handlers de POST do admin
// (`admin/oportunidade.php`, `admin/venda.php` — um consultor clicando
// "mudar etapa"/"marcar perdida"/"cancelar venda"): uma contenção de
// escrita genuína ali virava um PHP Fatal Error cru na tela do usuário,
// sem nenhum try/catch pra evitar — provável causa real do "Erro 500
// relatado ao salvar, não reproduzido" já registrado antes (nunca
// reproduzido em teste isolado porque contenção de verdade só acontece
// com concorrência real de produção, não dá pra simular sozinho). Em vez
// de caçar e envolver cada chamada de `mudarEtapa()`/`mudarEtapaVenda()`
// espalhada pelo admin uma por uma (arriscado esquecer alguma — eram ~15
// call sites diferentes), registrado aqui, em `includes/db.php`
// (carregado por PRATICAMENTE toda entrada do sistema — admin, webhook,
// crons, wizard público), como rede de segurança única: nenhum Throwable
// esquecido derruba mais uma tela com stack trace cru pro usuário — loga
// certo (mesmo `storage/logs/php_errors.log` de sempre, formato
// `"...Fatal error: Uncaught..."` que `admin/saude.php` já sabe
// reconhecer via `str_contains()`, nenhuma mudança precisou lá) e responde
// com algo limpo em vez do dump padrão do PHP. Nunca substitui um
// try/catch já existente (só herda o Throwable quando NENHUM catch pegou
// antes), e nunca impede a subida do busy_timeout acima de ser a correção
// de verdade — é só o que sobra depois de reduzir a contenção real.
set_exception_handler(function (Throwable $e): void {
    error_log(sprintf(
        'PHP Fatal error: Uncaught %s: %s in %s:%d [%s]',
        get_class($e), $e->getMessage(), $e->getFile(), $e->getLine(),
        // 28/10/2026 — de qual tela/cron veio, pra Saúde do sistema mostrar
        PHP_SAPI === 'cli' ? 'cli ' . basename((string)($_SERVER['argv'][0] ?? '')) : (($_SERVER['REQUEST_METHOD'] ?? '') . ' ' . strtok((string)($_SERVER['REQUEST_URI'] ?? ''), '?'))
    ));
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, $e->getMessage() . "\n");
        exit(1);
    }
    if (!headers_sent()) {
        http_response_code(500);
    }
    echo 'Erro interno — tivemos uma instabilidade momentânea (ex: contenção de escrita no banco). '
       . 'Recarregue a página e tente de novo; se persistir, avise o suporte.';
});

// Complementa o handler acima: cobre erro fatal do PHP que NUNCA vira uma
// Throwable capturável (ex: função indefinida, esgotamento de memória) —
// set_exception_handler() só pega Throwable de verdade, não isso.
register_shutdown_function(function (): void {
    $err = error_get_last();
    if (!$err || !in_array($err['type'], [E_ERROR, E_PARSE, E_COMPILE_ERROR, E_CORE_ERROR], true)) {
        return;
    }
    error_log(sprintf('PHP Fatal error: %s in %s:%d', $err['message'], $err['file'], $err['line']));
    if (PHP_SAPI !== 'cli' && !headers_sent()) {
        http_response_code(500);
        echo 'Erro interno — tivemos uma instabilidade momentânea. '
           . 'Recarregue a página e tente de novo; se persistir, avise o suporte.';
    }
});

/**
 * 07/12/2026, "banco sempre está dando ocupado em alguns casos agora em
 * cancelamento contrato" — causa real: no SQLite, um SELECT lido só com
 * fetch()/fetchColumn() (1 linha, sem ler até o fim) deixa o cursor aberto e
 * PRENDE uma foto antiga do banco. Se outro processo gravar nesse meio-tempo,
 * a próxima gravação desta conexão falha NA HORA com "database is locked"
 * (o busy_timeout não ajuda nesse caso). Testado: com o cursor aberto falha
 * em 0s; fechado, grava normal. Esta classe lê o resultado inteiro na 1ª
 * chamada de fetch()/fetchColumn()/foreach e fecha o cursor — mesmo
 * comportamento pra quem usa, sem foto presa. Mesmo motivo do closeCursor()
 * do webhook (24/11/2026).
 */
class FastcarStatement extends PDOStatement {
    private ?array $buf = null;
    private int $pos = 0;

    protected function __construct() {}

    public function execute(?array $params = null): bool {
        $this->buf = null;
        $this->pos = 0;
        return parent::execute($params);
    }

    private function carregar(): void {
        if ($this->buf === null) {
            $this->buf = $this->columnCount() > 0 ? parent::fetchAll(PDO::FETCH_BOTH) : [];
            $this->pos = 0;
            parent::closeCursor();
        }
    }

    private static function projetar(array $row, int $mode): array {
        $out = [];
        foreach ($row as $k => $v) {
            if ($mode === PDO::FETCH_BOTH || ($mode === PDO::FETCH_NUM) === is_int($k)) $out[$k] = $v;
        }
        return $out;
    }

    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed {
        if ($mode === PDO::FETCH_DEFAULT) $mode = PDO::FETCH_ASSOC;
        if (!in_array($mode, [PDO::FETCH_ASSOC, PDO::FETCH_NUM, PDO::FETCH_BOTH], true) || $cursorOrientation !== PDO::FETCH_ORI_NEXT) {
            return parent::fetch($mode, $cursorOrientation, $cursorOffset);
        }
        $this->carregar();
        $row = $this->buf[$this->pos] ?? null;
        if ($row === null) return false;
        $this->pos++;
        return self::projetar($row, $mode);
    }

    public function fetchColumn(int $column = 0): mixed {
        $this->carregar();
        $row = $this->buf[$this->pos] ?? null;
        if ($row === null) return false;
        $this->pos++;
        return $row[$column] ?? false;
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array {
        if ($this->buf === null) return parent::fetchAll($mode, ...$args);
        $resto = array_slice($this->buf, $this->pos);
        $this->pos = count($this->buf);
        if ($mode === PDO::FETCH_DEFAULT) $mode = PDO::FETCH_ASSOC;
        if ($mode === PDO::FETCH_COLUMN) {
            $c = (int)($args[0] ?? 0);
            return array_map(fn($r) => $r[$c] ?? null, $resto);
        }
        if (!in_array($mode, [PDO::FETCH_ASSOC, PDO::FETCH_NUM, PDO::FETCH_BOTH], true)) $mode = PDO::FETCH_ASSOC;
        return array_map(fn($r) => self::projetar($r, $mode), $resto);
    }

    public function closeCursor(): bool {
        $this->buf = [];
        $this->pos = 0;
        return parent::closeCursor();
    }

    public function getIterator(): Iterator {
        $this->carregar();
        $resto = array_slice($this->buf, $this->pos);
        $this->pos = count($this->buf);
        return new ArrayIterator(array_map(fn($r) => self::projetar($r, PDO::FETCH_ASSOC), $resto));
    }
}

function getDB(): PDO {
    static $db = null;
    if ($db === null) {
        $novo = !file_exists(DB_PATH);
        $db = new PDO('sqlite:' . DB_PATH);
        $db->exec('PRAGMA busy_timeout=15000');
        $db->exec('PRAGMA journal_mode=WAL');
        // 29/09/2026, "melhora desempenho velocidade do sistema" — 3
        // PRAGMAs de leitura por conexão (nunca persistem no arquivo do
        // banco, sempre reaplicados aqui): synchronous=NORMAL é o padrão
        // recomendado com WAL (já dá durabilidade contra crash, só reduz
        // fsync a cada commit — diferente de FULL, que sincroniza no disco
        // toda escrita); cache_size maior (20MB) evita reler do disco
        // dentro da mesma request; temp_store=MEMORY tira a ordenação da
        // query principal do funil (ORDER BY CASE temperatura_lead...) de
        // um arquivo temporário em disco pra RAM.
        $db->exec('PRAGMA synchronous=NORMAL');
        $db->exec('PRAGMA cache_size=-20000');
        $db->exec('PRAGMA temp_store=MEMORY');
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $db->setAttribute(PDO::ATTR_STATEMENT_CLASS, [FastcarStatement::class]);
        if ($novo) {
            criarSchema($db);
        }
    }
    return $db;
}

function criarSchema(PDO $db): void {
    $sql = file_get_contents(dirname(__DIR__) . '/install/schema.sql');
    $db->exec($sql);
}

/**
 * Roda uma escrita única (1 INSERT/UPDATE) com retry rápido se bater em
 * "database is locked" — nunca em volta de um `beginTransaction()` já
 * aberto (o retry reabriria a mesma transação por cima, risco de efeito
 * duplicado); só pra uma escrita isolada e idempotente (ex: um UPDATE
 * simples que sempre grava o mesmo valor final, não importa quantas
 * vezes rode).
 *
 * 23/10/2026, achado real ("as imgens do inbox está dando problema e o
 * audio também" — texto cru "[image]"/"[audio]" aparecendo no lugar da
 * mídia): `storage/logs/whatsapp_midia_debug.log` mostrava 4 fotos
 * DIFERENTES do mesmo cliente, quase no mesmo segundo, todas falhando
 * com "SQLSTATE[HY000]: General error: 5 database is locked" — burst de
 * várias fotos chegando quase juntas, cada uma passando por um upload
 * lento pro Google Drive (`salvarArquivoGeradoComoDocumento()`,
 * `garantirPastaDriveCliente()`) ANTES de escrever no banco, fazendo
 * vários processos PHP-FPM colidirem na escrita final no mesmo instante.
 * `PRAGMA busy_timeout=15000` já faz o SQLite esperar até 15s sozinho
 * ANTES de lançar essa exceção — se mesmo assim falhou, a contenção
 * durou mais que isso; o `try/catch` que já existia em volta
 * (`salvarMidiaWhatsappRecebida()`) evitava o webhook cair, mas nunca
 * tentava de novo — a mídia ficava perdida PRA SEMPRE pra essa mensagem,
 * sem nenhum jeito automático de recuperar. Tentar de novo um pouco
 * depois (o outro escritor que colidiu já deve ter liberado o lock a
 * essa altura) resolve sem precisar refazer o trabalho caro (download/
 * upload pro Drive) — só a escrita em si é repetida.
 */
function executarComRetryDeLock(callable $fn, int $tentativas = 3) {
    for ($i = 1; $i <= $tentativas; $i++) {
        try {
            return $fn();
        } catch (PDOException $e) {
            $ehLock = str_contains($e->getMessage(), 'database is locked')
                || str_contains($e->getMessage(), 'SQLITE_BUSY');
            if (!$ehLock || $i === $tentativas) throw $e;
            usleep(random_int(150000, 400000) * $i); // 150-400ms, crescendo a cada tentativa
        }
    }
    return null; // inalcançável (loop sempre retorna ou lança), só satisfaz o analisador estático
}

// Referência compartilhada entre getConfig()/setConfig() — sem isso,
// setConfig() não tinha como atualizar o cache estático de getConfig()
// (cada função tem seu próprio `static`, não existe jeito de um mexer no
// do outro diretamente). Achado real: 16/09/2026, teto configurável da
// fila de leads (fila_leads_max_ativas) parecia "não salvar" — na
// verdade salvava certo no banco, mas se getConfig() já tivesse rodado
// ANTES do setConfig() na mesma request (ex: alguma leitura de config
// cedo no bootstrap), as leituras seguintes na mesma request continuavam
// vendo o valor velho até a próxima request (PHP-FPM reseta `static`
// entre requests, então o bug só aparecia DENTRO da mesma request que
// salvava e logo em seguida lia de novo).
// 12/11/2026, "sistema lento / foca no inbox" — antes, a 1ª chamada de
// getConfig() em cada request carregava a tabela `config` INTEIRA na memória.
// Essa tabela acumula milhares de chaves de controle (presenca_*, avisos,
// dedups, caches JSON de FIPE/ZapCar/CNPJ...) e o WhatsApp Box faz várias
// requests por segundo por consultor — cada uma lendo tudo à toa. Agora cada
// chave é buscada sozinha (consulta pela chave primária, instantânea) e
// memorizada na própria request; getConfig() sem argumento ainda carrega tudo.
function &configCache(): array {
    static $cache = [];
    return $cache;
}

function &configCacheCompleto(): bool {
    static $completo = false;
    return $completo;
}

function getConfig(?string $chave = null) {
    $cache = &configCache();
    if ($chave !== null) {
        if (array_key_exists($chave, $cache)) return $cache[$chave];
        $completo = &configCacheCompleto();
        if ($completo) return null;
        $st = getDB()->prepare("SELECT valor FROM config WHERE chave = ?");
        $st->execute([$chave]);
        $v = $st->fetchColumn();
        $cache[$chave] = ($v === false) ? null : $v;
        return $cache[$chave];
    }
    $completo = &configCacheCompleto();
    if (!$completo) {
        foreach (getDB()->query("SELECT chave, valor FROM config") as $row) {
            $cache[$row['chave']] = $row['valor'];
        }
        $completo = true;
    }
    return array_filter($cache, fn($v) => $v !== null);
}

/**
 * 24/10/2026 — "database is locked" ao subir várias fotos (vistoria/revenda):
 * outra escrita segurou o banco mais que o busy_timeout. Tenta de novo
 * algumas vezes antes de desistir — só pra escrita curta e idempotente
 * (INSERT de 1 linha, cache), nunca em volta de chamada de rede.
 */
function dbComRetry(callable $fn, int $tentativas = 4) {
    for ($i = 1; ; $i++) {
        try {
            return $fn();
        } catch (PDOException $e) {
            if ($i >= $tentativas || stripos($e->getMessage(), 'locked') === false) throw $e;
            usleep(700000 * $i);
        }
    }
}

function setConfig(string $chave, string $valor): void {
    $db = getDB();
    $db->prepare("INSERT INTO config (chave, valor) VALUES (?, ?)
                  ON CONFLICT(chave) DO UPDATE SET valor = excluded.valor")
       ->execute([$chave, $valor]);
    $cache = &configCache();
    $cache[$chave] = $valor;
}
