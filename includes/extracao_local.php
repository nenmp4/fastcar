<?php
/**
 * Leitura de documento SEM IA — fallback da extração por Gemini
 * (includes/extracao_documentos.php). 01/12/2026, "tem outra forma de
 * extrair dados sem ia" → "fallback".
 *
 * Só funciona em PDF com TEXTO dentro (CRLV-e, CNH digital e contrato
 * baixados do app/site do banco). Foto ou PDF escaneado não tem texto:
 * aqui devolve vazio e a tela segue pra digitação manual, igual sempre.
 *
 * Só extrai o que dá pra CONFERIR por regra fixa — nunca chuta (regra #3):
 *   CPF (dígito verificador), placa (formato antigo e Mercosul), RENAVAM
 *   (dígito verificador), chassi (17 caracteres, sem I/O/Q), ano
 *   fabricação/modelo e nº de registro da CNH (perto do rótulo).
 * Nome, endereço, marca, modelo e banco ficam de fora: não tem regra que
 * separe com segurança (no comprovante, o 1º CEP costuma ser da empresa).
 */

/** Texto do PDF: pdftotext quando o servidor tem, senão leitura simples em PHP. */
function extracaoLocalTextoPdf(string $conteudo): string {
    if (strncmp($conteudo, '%PDF', 4) !== 0) return '';
    $texto = _extracaoLocalPdftotext($conteudo);
    if (trim($texto) === '') $texto = _extracaoLocalPdfPhp($conteudo);
    return $texto;
}

function _extracaoLocalPdftotext(string $conteudo): string {
    if (!function_exists('proc_open')) return '';
    $bin = is_executable('/usr/bin/pdftotext') ? '/usr/bin/pdftotext' : (is_executable('/usr/local/bin/pdftotext') ? '/usr/local/bin/pdftotext' : '');
    if ($bin === '') return '';
    $tmp = tempnam(sys_get_temp_dir(), 'fcpdf');
    if ($tmp === false) return '';
    try {
        file_put_contents($tmp, $conteudo);
        $proc = @proc_open([$bin, '-layout', '-q', $tmp, '-'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($proc)) return '';
        $saida = stream_get_contents($pipes[1]);
        fclose($pipes[1]); fclose($pipes[2]);
        proc_close($proc);
        return (string)$saida;
    } catch (Throwable $e) {
        return '';
    } finally {
        @unlink($tmp);
    }
}

/** Leitura simples: descomprime os streams e junta as strings dos operadores Tj/TJ. */
function _extracaoLocalPdfPhp(string $conteudo): string {
    $partes = [];
    if (!preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $conteudo, $m)) return '';
    foreach ($m[1] as $bruto) {
        $dados = @gzuncompress($bruto);
        if ($dados === false) $dados = @gzinflate($bruto);
        if ($dados === false) $dados = $bruto;
        if (!preg_match('/T[jJ*\']/', $dados)) continue;
        // Uma linha por bloco BT...ET; string literal (...) e hexadecimal <...>.
        if (!preg_match_all('/BT(.*?)ET/s', $dados, $blocos)) continue;
        foreach ($blocos[1] as $bloco) {
            $linha = '';
            preg_match_all('/\((?:\\\\.|[^\\\\)])*\)|<[0-9A-Fa-f\s]+>/', $bloco, $strs);
            foreach ($strs[0] as $s) {
                if ($s[0] === '(') {
                    $s = substr($s, 1, -1);
                    $s = preg_replace_callback('/\\\\([0-7]{1,3}|.)/s', function ($x) {
                        $c = $x[1];
                        if (ctype_digit($c)) return chr(octdec($c) & 0xFF);
                        return ['n' => "\n", 'r' => '', 't' => ' ', 'b' => '', 'f' => ''][$c] ?? $c;
                    }, $s);
                } else {
                    $hex = preg_replace('/\s+/', '', substr($s, 1, -1));
                    if (strlen($hex) % 2) $hex .= '0';
                    $s = (string)@hex2bin($hex);
                    if (strlen($s) % 2 === 0 && preg_match('/^(\x00[\x20-\x7e])+$/', $s)) $s = str_replace("\x00", '', $s);
                }
                $linha .= $s;
            }
            $partes[] = $linha;
        }
    }
    $texto = implode("\n", $partes);
    if (!mb_check_encoding($texto, 'UTF-8')) $texto = mb_convert_encoding($texto, 'UTF-8', 'ISO-8859-1');
    return $texto;
}

function extracaoLocalCpfValido(string $cpf): bool {
    $d = preg_replace('/\D/', '', $cpf);
    if (strlen($d) !== 11 || preg_match('/^(\d)\1{10}$/', $d)) return false;
    for ($t = 9; $t < 11; $t++) {
        $s = 0;
        for ($i = 0; $i < $t; $i++) $s += (int)$d[$i] * ($t + 1 - $i);
        if ((int)$d[$t] !== ((10 * $s) % 11) % 10) return false;
    }
    return true;
}

function extracaoLocalRenavamValido(string $r): bool {
    $d = preg_replace('/\D/', '', $r);
    if (strlen($d) === 9) $d = '00' . $d;
    if (strlen($d) !== 11 || preg_match('/^(\d)\1{10}$/', $d)) return false;
    $base = strrev(substr($d, 0, 10));
    $pesos = [2, 3, 4, 5, 6, 7, 8, 9, 2, 3];
    $s = 0;
    for ($i = 0; $i < 10; $i++) $s += (int)$base[$i] * $pesos[$i];
    $dv = 11 - ($s % 11);
    if ($dv >= 10) $dv = 0;
    return $dv === (int)$d[10];
}

/** Texto em maiúsculas sem acento, pra busca de rótulo. */
function _extracaoLocalNormalizar(string $t): string {
    $t = mb_strtoupper($t, 'UTF-8');
    $t = strtr($t, ['Á'=>'A','À'=>'A','Â'=>'A','Ã'=>'A','É'=>'E','Ê'=>'E','Í'=>'I','Ó'=>'O','Ô'=>'O','Õ'=>'O','Ú'=>'U','Ç'=>'C']);
    return $t;
}

/**
 * Tipo provável pelo texto ('cnh'|'crlv'|'contrato_financiamento'|'') —
 * usado pra nunca aplicar CPF do proprietário de um CRLV no slot da CNH.
 */
function extracaoLocalTipoProvavel(string $texto): string {
    $n = _extracaoLocalNormalizar($texto);
    if (str_contains($n, 'CERTIFICADO DE REGISTRO') || str_contains($n, 'LICENCIAMENTO DE VEICULO') || str_contains($n, 'CRLV')) return 'crlv';
    if (str_contains($n, 'CARTEIRA NACIONAL DE HABILITACAO') || str_contains($n, 'PERMISSAO PARA DIRIGIR')) return 'cnh';
    if (str_contains($n, 'CEDULA DE CREDITO BANCARIO') || str_contains($n, 'ALIENACAO FIDUCIARIA') || str_contains($n, 'FINANCIAMENTO')) return 'contrato_financiamento';
    return '';
}

/**
 * Lê um documento sem IA. Mesmo formato de extrairDadosDocumentoComIA():
 * campos do tipo (vazio quando não achou) + '_documento_correto' /
 * '_tipo_real_se_diferente'. Array vazio quando o arquivo não tem texto.
 */
function extrairDadosDocumentoSemIA(string $tipo, array $arquivo): array {
    $campos = EXTRACAO_DOCUMENTO_CAMPOS[$tipo] ?? [];
    if (!$campos) return [];
    $conteudo = (string)($arquivo['content'] ?? '');
    if (strlen($conteudo) > 40 * 1024 * 1024) return [];
    $texto = extracaoLocalTextoPdf($conteudo);
    if (mb_strlen(trim($texto)) < 30) return [];

    $r = array_fill_keys($campos, '');
    $r['_documento_correto'] = true;
    $r['_tipo_real_se_diferente'] = '';

    $provavel = extracaoLocalTipoProvavel($texto);
    $rotulos = ['cnh' => 'CNH', 'crlv' => 'CRLV (documento do veículo)', 'contrato_financiamento' => 'contrato de financiamento'];
    // Só a troca que contamina dado: documento do VEÍCULO no slot da PESSOA (e vice-versa).
    if (($tipo === 'cnh' && $provavel === 'crlv') || ($tipo === 'crlv' && $provavel === 'cnh')) {
        $r['_documento_correto'] = false;
        $r['_tipo_real_se_diferente'] = $rotulos[$provavel];
        return $r;
    }

    $n = _extracaoLocalNormalizar($texto);
    $soLinhas = array_values(array_filter(array_map('trim', preg_split('/\R/', $n)), fn($l) => $l !== ''));

    if (in_array('cpf', $campos, true) && preg_match_all('/(?<!\d)(\d{3}\.?\d{3}\.?\d{3}[-\s]?\d{2})(?!\d)/', $n, $mm)) {
        foreach ($mm[1] as $c) {
            if (extracaoLocalCpfValido($c)) { $r['cpf'] = preg_replace('/\D/', '', $c); break; }
        }
    }
    if (in_array('cnh', $campos, true)) {
        foreach ($soLinhas as $i => $l) {
            if (!str_contains($l, 'REGISTRO')) continue;
            $janela = $l . ' ' . ($soLinhas[$i + 1] ?? '');
            if (preg_match('/(?<!\d)(\d{11})(?!\d)/', $janela, $mc) && $mc[1] !== $r['cpf']) { $r['cnh'] = $mc[1]; break; }
        }
    }
    if (in_array('veiculo_placa', $campos, true) && preg_match_all('/(?<![A-Z0-9])([A-Z]{3})[-\s]?(\d[A-Z0-9]\d{2})(?![A-Z0-9])/', $n, $mp, PREG_SET_ORDER)) {
        foreach ($mp as $p) {
            if (in_array($p[1], ['CPF', 'CEP', 'CNH', 'UF', 'RG'], true)) continue;
            $r['veiculo_placa'] = $p[1] . $p[2];
            break;
        }
    }
    if (in_array('veiculo_renavam', $campos, true) && preg_match_all('/(?<!\d)(\d{9}|\d{11})(?!\d)/', $n, $mr)) {
        // Prefere o número perto do rótulo RENAVAM; senão o 1º válido.
        $posRot = strpos($n, 'RENAVAM');
        $melhor = '';
        foreach ($mr[1] as $num) {
            if (!extracaoLocalRenavamValido($num) || $num === $r['cpf']) continue;
            if ($melhor === '') $melhor = $num;
            if ($posRot !== false) {
                $pos = strpos($n, $num);
                if ($pos !== false && $pos > $posRot && $pos - $posRot < 200) { $melhor = $num; break; }
            }
        }
        if ($melhor !== '') $r['veiculo_renavam'] = str_pad($melhor, 11, '0', STR_PAD_LEFT);
    }
    if (in_array('veiculo_chassi', $campos, true) && preg_match_all('/(?<![A-Z0-9])([A-HJ-NPR-Z0-9]{17})(?![A-Z0-9])/', $n, $mch)) {
        foreach ($mch[1] as $ch) {
            // Precisa misturar letra e número (17 dígitos puros não é chassi).
            if (preg_match('/[A-Z]/', $ch) && preg_match('/\d/', $ch)) { $r['veiculo_chassi'] = $ch; break; }
        }
    }
    if (in_array('veiculo_ano', $campos, true) && preg_match('/(?<!\d)(19[89]\d|20[0-4]\d)\s*\/\s*(19[89]\d|20[0-4]\d)(?!\d)/', $n, $ma)) {
        $r['veiculo_ano'] = $ma[1] . '/' . $ma[2];
    }
    return $r;
}
