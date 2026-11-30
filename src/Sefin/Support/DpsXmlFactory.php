<?php

declare(strict_types=1);

namespace SefinSdk\Support;

use DOMDocument;
use DOMElement;
use SefinSdk\Exception\ValidationException;

final class DpsXmlFactory
{
    public const NFSE_NS = 'http://www.sped.fazenda.gov.br/nfse';

    /**
     * Monta um XML de DPS (layout 1.01) a partir de um payload em array.
     *
     * Estrutura esperada (baseada no XML fornecido pelo cliente):
     * - infDPS:
     *   - Id (string) ou será derivado de cLocEmi + prest + serie + nDPS
     *   - tpAmb (1|2), dhEmi (ISO8601), verAplic, serie, nDPS, dCompet (YYYY-MM-DD)
     *   - tpEmit, finNFSe? (0|1|2), cLocEmi
     *   - subst?: { chSubstda (50 chars), cMotivo (1|2|3|4|5|99), xMotivo? (15-255 chars, obrigatório quando cMotivo=99) }
     *   - prest: { CNPJ|CPF, email?, regTrib: { opSimpNac, regApTribSN? (1|2|3, obrigatório quando opSimpNac=3), regEspTrib } }
     *   - toma?: { CNPJ|CPF, xNome?, end?: { endNac?: { cMun?, CEP? }, xLgr?, nro?, xCpl?, xBairro? }, fone?, email? }
     *   - indDest? (0|1). NT 009 release 2: obrigatório na produção restrita, entre toma e serv. Em tpAmb 2, a omissão grava 0.
     *   - dest?: quando indDest=1. { CNPJ|CPF|NIF|cNaoNIF, xNome, end?: { endNac?: { cMun?, CEP? }|endExt?: { cPais, cEndPost, xCidade, xEstProvReg }, xLgr, nro, xCpl?, xBairro }, fone?, email? }
     *   - serv: { locPrest: { cLocPrestacao }, cServ: { cTribNac, cTribMun?, xDescServ }, atvEvento?: { xNome, dtIni, dtFim, idAtvEvt?|end?: { CEP?|endExt?: { cEndPost, xCidade, xEstProvReg }, xLgr, nro, xCpl?, xBairro } } }
     *   - valores: { vServPrest: { vServ }, trib: { tribMun: { tribISSQN, tpRetISSQN }, totTrib?: { vTotTrib?: { vTotTribFed, vTotTribEst, vTotTribMun } } } }
     *
     * @param array<string, mixed> $payload
     */
    public static function fromArray(array $payload): string
    {
        $inf = is_array($payload['infDPS'] ?? null) ? $payload['infDPS'] : $payload;

        $tpAmb = (string) ($inf['tpAmb'] ?? '');
        $dhEmi = (string) ($inf['dhEmi'] ?? '');
        $verAplic = (string) ($inf['verAplic'] ?? '');
        $serie = (string) ($inf['serie'] ?? '');
        $nDps = (string) ($inf['nDPS'] ?? '');
        $dCompet = (string) ($inf['dCompet'] ?? '');
        $tpEmit = (string) ($inf['tpEmit'] ?? '');
        $finNfseRaw = $inf['finNFSe'] ?? null;
        $finNfse = is_scalar($finNfseRaw) ? trim((string) $finNfseRaw) : '';
        $cLocEmi = (string) ($inf['cLocEmi'] ?? '');

        foreach ([
            'tpAmb' => $tpAmb,
            'dhEmi' => $dhEmi,
            'serie' => $serie,
            'nDPS' => $nDps,
            'dCompet' => $dCompet,
            'tpEmit' => $tpEmit,
            'cLocEmi' => $cLocEmi,
        ] as $field => $value) {
            if (trim($value) === '') {
                throw new ValidationException(sprintf('%s is required to build DPS XML.', $field));
            }
        }

        $prest = is_array($inf['prest'] ?? null) ? $inf['prest'] : null;
        if ($prest === null) {
            throw new ValidationException('prest is required to build DPS XML.');
        }

        $doc = new DOMDocument('1.0', 'UTF-8');
        $doc->formatOutput = false;
        $doc->preserveWhiteSpace = false;

        $dps = $doc->createElementNS(self::NFSE_NS, 'DPS');
        $dps->setAttribute('versao', (string) ($payload['versao'] ?? $inf['versao'] ?? '1.01'));
        $doc->appendChild($dps);

        $infDps = $doc->createElementNS(self::NFSE_NS, 'infDPS');
        $id = (string) ($inf['Id'] ?? $inf['id'] ?? '');
        if (trim($id) === '') {
            $id = self::deriveId($inf, $prest);
        }
        $infDps->setAttribute('Id', $id);
        $dps->appendChild($infDps);

        self::appendText($doc, $infDps, 'tpAmb', $tpAmb);
        self::appendText($doc, $infDps, 'dhEmi', $dhEmi);
        if (trim($verAplic) !== '') {
            self::appendText($doc, $infDps, 'verAplic', $verAplic);
        }
        self::appendText($doc, $infDps, 'serie', $serie);
        self::appendText($doc, $infDps, 'nDPS', $nDps);
        self::appendText($doc, $infDps, 'dCompet', $dCompet);
        self::appendText($doc, $infDps, 'tpEmit', $tpEmit);
        // NT 009: finNFSe fica em infDPS, entre tpEmit e cLocEmi.
        // Só sai quando preenchido: o leiaute antigo de produção vale até 30/11
        // e rejeita a tag (E1235). 0 é NFS-e regular e precisa ser gravado.
        if ($finNfse !== '') {
            self::appendText($doc, $infDps, 'finNFSe', $finNfse);
        }
        self::appendText($doc, $infDps, 'cLocEmi', $cLocEmi);

        $subst = is_array($inf['subst'] ?? null) ? $inf['subst'] : null;
        if ($subst !== null) {
            self::appendSubst($doc, $infDps, $subst);
        }

        self::appendPrest($doc, $infDps, $prest);

        $toma = is_array($inf['toma'] ?? null) ? $inf['toma'] : null;
        if ($toma !== null) {
            self::appendToma($doc, $infDps, $toma);
        }

        // NT 009 release 2 (XSD 2026-11-24): indDest sai de IBSCBS e fica na raiz
        // de infDPS, depois de toma e antes de serv. Sem a tag, a produção restrita
        // rejeita serv com E1235. Em tpAmb 2, a omissão vale 0 (destinatário = tomador).
        // Em produção a tag só sai quando vier preenchida: o leiaute antigo rejeita a tag.
        $indDestRaw = $inf['indDest'] ?? null;
        $indDest = is_scalar($indDestRaw) ? trim((string) $indDestRaw) : '';
        if ($indDest === '' && $tpAmb === '2') {
            $indDest = '0';
        }
        if ($indDest !== '') {
            if (!in_array($indDest, ['0', '1'], true)) {
                throw new ValidationException('infDPS.indDest must be 0 or 1.');
            }
            self::appendText($doc, $infDps, 'indDest', $indDest);
        }

        $dest = is_array($inf['dest'] ?? null) ? $inf['dest'] : null;
        if ($dest !== null && $indDest !== '1') {
            throw new ValidationException('infDPS.dest requires indDest = 1.');
        }
        if ($indDest === '1' && $dest === null) {
            throw new ValidationException('infDPS.dest is required when indDest is 1.');
        }
        if ($dest !== null) {
            self::appendDest($doc, $infDps, $dest);
        }

        $serv = is_array($inf['serv'] ?? null) ? $inf['serv'] : null;
        if ($serv === null) {
            throw new ValidationException('serv is required to build DPS XML.');
        }
        self::appendServ($doc, $infDps, $serv);

        $valores = is_array($inf['valores'] ?? null) ? $inf['valores'] : null;
        if ($valores === null) {
            throw new ValidationException('valores is required to build DPS XML.');
        }
        self::appendValores($doc, $infDps, $valores);

        return $doc->saveXML($doc->documentElement) ?: '';
    }

    /**
     * @param array<string, mixed> $inf
     * @param array<string, mixed> $prest
     */
    private static function deriveId(array $inf, array $prest): string
    {
        $cLocEmi = preg_replace('/\\D+/', '', (string) ($inf['cLocEmi'] ?? '')) ?: '';
        $serie = (string) ($inf['serie'] ?? '');
        $nDps = (string) ($inf['nDPS'] ?? '');
        $tpInsc = isset($prest['CPF']) ? '1' : '2';
        $insc = preg_replace('/\\D+/', '', (string) ($prest['CNPJ'] ?? $prest['CPF'] ?? '')) ?: '';

        if ($cLocEmi === '' || $insc === '' || trim($serie) === '' || trim($nDps) === '') {
            throw new ValidationException('Unable to derive infDPS Id. Provide infDPS.Id explicitly.');
        }

        // Segue o padrão comum observado: DPS + cMun(7) + tpInsc(1) + insc(padded) + serie(padded 5) + nDPS(padded 15)
        $cMun = str_pad($cLocEmi, 7, '0', STR_PAD_LEFT);
        $inscPad = str_pad($insc, $tpInsc === '1' ? 11 : 14, '0', STR_PAD_LEFT);
        $seriePad = str_pad($serie, 5, '0', STR_PAD_LEFT);
        $nPad = str_pad($nDps, 15, '0', STR_PAD_LEFT);

        return 'DPS' . $cMun . $tpInsc . $inscPad . $seriePad . $nPad;
    }

    private static function appendText(DOMDocument $doc, DOMElement $parent, string $name, string $value): void
    {
        $el = $doc->createElementNS(self::NFSE_NS, $name);
        $el->appendChild($doc->createTextNode($value));
        $parent->appendChild($el);
    }

    /**
     * Códigos de motivo válidos para substituição de NFS-e:
     * 1 = Desenquadramento de NFS-e do Simples Nacional
     * 2 = Enquadramento de NFS-e no Simples Nacional
     * 3 = Inclusão Retroativa de Imunidade/Isenção para NFS-e
     * 4 = Exclusão Retroativa de Imunidade/Isenção para NFS-e
     * 5 = Rejeição de NFS-e pelo tomador ou pelo intermediário
     * 99 = Outros (xMotivo obrigatório)
     *
     * @param array<string, mixed> $subst
     */
    private static function appendSubst(DOMDocument $doc, DOMElement $infDps, array $subst): void
    {
        $chSubstda = (string) ($subst['chSubstda'] ?? '');
        if (trim($chSubstda) === '') {
            throw new ValidationException('subst.chSubstda is required.');
        }

        $cMotivo = (string) ($subst['cMotivo'] ?? '');
        if (trim($cMotivo) === '') {
            throw new ValidationException('subst.cMotivo is required.');
        }

        $validMotivos = ['1', '2', '3', '4', '5', '99'];
        if (!in_array($cMotivo, $validMotivos, true)) {
            throw new ValidationException(
                sprintf('subst.cMotivo "%s" is invalid. Allowed values: %s.', $cMotivo, implode(', ', $validMotivos))
            );
        }

        $xMotivo = (string) ($subst['xMotivo'] ?? '');
        if ($cMotivo === '99' && trim($xMotivo) === '') {
            throw new ValidationException('subst.xMotivo is required when subst.cMotivo is 99.');
        }

        $substEl = $doc->createElementNS(self::NFSE_NS, 'subst');
        $infDps->appendChild($substEl);

        self::appendText($doc, $substEl, 'chSubstda', $chSubstda);
        self::appendText($doc, $substEl, 'cMotivo', $cMotivo);

        if (trim($xMotivo) !== '') {
            self::appendText($doc, $substEl, 'xMotivo', $xMotivo);
        }
    }

    /**
     * @param array<string, mixed> $prest
     */
    private static function appendPrest(DOMDocument $doc, DOMElement $infDps, array $prest): void
    {
        $prestEl = $doc->createElementNS(self::NFSE_NS, 'prest');
        $infDps->appendChild($prestEl);

        $cpf = (string) ($prest['CPF'] ?? '');
        $cnpj = (string) ($prest['CNPJ'] ?? '');
        if (trim($cpf) !== '') {
            self::appendText($doc, $prestEl, 'CPF', $cpf);
        } elseif (trim($cnpj) !== '') {
            self::appendText($doc, $prestEl, 'CNPJ', $cnpj);
        } else {
            throw new ValidationException('prest.CPF or prest.CNPJ is required.');
        }

        $email = (string) ($prest['email'] ?? '');
        if (trim($email) !== '') {
            self::appendText($doc, $prestEl, 'email', $email);
        }

        $regTrib = is_array($prest['regTrib'] ?? null) ? $prest['regTrib'] : null;
        if ($regTrib === null) {
            throw new ValidationException('prest.regTrib is required.');
        }

        $regTribEl = $doc->createElementNS(self::NFSE_NS, 'regTrib');
        $prestEl->appendChild($regTribEl);

        $opSimpNac = trim((string) ($regTrib['opSimpNac'] ?? ''));
        $regApTribSnRaw = $regTrib['regApTribSN'] ?? null;
        $regApTribSn = is_scalar($regApTribSnRaw) ? trim((string) $regApTribSnRaw) : '';
        $regEspTrib = trim((string) ($regTrib['regEspTrib'] ?? ''));

        // E0166: ME/EPP (opSimpNac 3) precisa informar o regime de apuração do SN.
        // E0162: não optante (1) e MEI (2) não podem informar esse campo.
        if ($opSimpNac === '3' && $regApTribSn === '') {
            throw new ValidationException('prest.regTrib.regApTribSN is required when opSimpNac is 3.');
        }
        if ($regApTribSn !== '' && in_array($opSimpNac, ['1', '2'], true)) {
            throw new ValidationException('prest.regTrib.regApTribSN must be omitted when opSimpNac is 1 or 2.');
        }
        if ($regApTribSn !== '' && !in_array($regApTribSn, ['1', '2', '3'], true)) {
            throw new ValidationException('prest.regTrib.regApTribSN must be 1, 2 or 3.');
        }
        // E0175: apuração integral pelo SN exige regime especial municipal "Nenhum".
        if ($opSimpNac === '3' && $regApTribSn === '1' && $regEspTrib !== '0') {
            throw new ValidationException('prest.regTrib.regEspTrib must be 0 when opSimpNac is 3 and regApTribSN is 1.');
        }

        self::appendText($doc, $regTribEl, 'opSimpNac', $opSimpNac);
        if ($regApTribSn !== '') {
            self::appendText($doc, $regTribEl, 'regApTribSN', $regApTribSn);
        }
        self::appendText($doc, $regTribEl, 'regEspTrib', $regEspTrib);
    }

    /**
     * @param array<string, mixed> $toma
     */
    private static function appendToma(DOMDocument $doc, DOMElement $infDps, array $toma): void
    {
        $tomaEl = $doc->createElementNS(self::NFSE_NS, 'toma');
        $infDps->appendChild($tomaEl);

        $cpf = (string) ($toma['CPF'] ?? '');
        $cnpj = (string) ($toma['CNPJ'] ?? '');
        if (trim($cpf) !== '') {
            self::appendText($doc, $tomaEl, 'CPF', $cpf);
        } elseif (trim($cnpj) !== '') {
            self::appendText($doc, $tomaEl, 'CNPJ', $cnpj);
        }

        $xNome = (string) ($toma['xNome'] ?? '');
        if (trim($xNome) !== '') {
            self::appendText($doc, $tomaEl, 'xNome', $xNome);
        }

        $end = is_array($toma['end'] ?? null) ? $toma['end'] : null;
        if ($end !== null) {
            $endEl = $doc->createElementNS(self::NFSE_NS, 'end');
            $tomaEl->appendChild($endEl);

            $endNac = is_array($end['endNac'] ?? null) ? $end['endNac'] : null;
            if ($endNac !== null) {
                $endNacEl = $doc->createElementNS(self::NFSE_NS, 'endNac');
                $endEl->appendChild($endNacEl);
                if (isset($endNac['cMun'])) {
                    self::appendText($doc, $endNacEl, 'cMun', (string) $endNac['cMun']);
                }
                if (isset($endNac['CEP'])) {
                    self::appendText($doc, $endNacEl, 'CEP', (string) $endNac['CEP']);
                }
            }

            foreach (['xLgr', 'nro', 'xCpl', 'xBairro'] as $field) {
                $v = (string) ($end[$field] ?? '');
                if (trim($v) !== '') {
                    self::appendText($doc, $endEl, $field, $v);
                }
            }
        }

        $fone = (string) ($toma['fone'] ?? '');
        if (trim($fone) !== '') {
            self::appendText($doc, $tomaEl, 'fone', $fone);
        }

        $email = (string) ($toma['email'] ?? '');
        if (trim($email) !== '') {
            self::appendText($doc, $tomaEl, 'email', $email);
        }
    }

    /**
     * Destinatário distinto do tomador (indDest = 1).
     *
     * @param array<string, mixed> $dest
     */
    private static function appendDest(DOMDocument $doc, DOMElement $infDps, array $dest): void
    {
        $destEl = $doc->createElementNS(self::NFSE_NS, 'dest');
        $infDps->appendChild($destEl);

        $docs = [
            'CNPJ' => trim((string) ($dest['CNPJ'] ?? '')),
            'CPF' => trim((string) ($dest['CPF'] ?? '')),
            'NIF' => trim((string) ($dest['NIF'] ?? '')),
            'cNaoNIF' => trim((string) ($dest['cNaoNIF'] ?? '')),
        ];
        $filled = array_filter($docs, static fn (string $value): bool => $value !== '');
        if (count($filled) !== 1) {
            throw new ValidationException('dest requires exactly one of CNPJ, CPF, NIF or cNaoNIF.');
        }
        foreach ($docs as $field => $value) {
            if ($value !== '') {
                self::appendText($doc, $destEl, $field, $value);
            }
        }

        $xNome = trim((string) ($dest['xNome'] ?? ''));
        if ($xNome === '') {
            throw new ValidationException('dest.xNome is required.');
        }
        self::appendText($doc, $destEl, 'xNome', $xNome);

        $end = is_array($dest['end'] ?? null) ? $dest['end'] : null;
        if ($end !== null) {
            self::appendPartyEnd($doc, $destEl, $end, 'dest.end');
        }

        $fone = trim((string) ($dest['fone'] ?? ''));
        if ($fone !== '') {
            self::appendText($doc, $destEl, 'fone', $fone);
        }

        $email = trim((string) ($dest['email'] ?? ''));
        if ($email !== '') {
            self::appendText($doc, $destEl, 'email', $email);
        }
    }

    /**
     * @param array<string, mixed> $end
     */
    private static function appendPartyEnd(DOMDocument $doc, DOMElement $parent, array $end, string $path): void
    {
        $endEl = $doc->createElementNS(self::NFSE_NS, 'end');
        $parent->appendChild($endEl);

        $endNac = is_array($end['endNac'] ?? null) ? $end['endNac'] : null;
        $endExt = is_array($end['endExt'] ?? null) ? $end['endExt'] : null;
        if ($endNac !== null && $endExt !== null) {
            throw new ValidationException(sprintf('%s.endNac and %s.endExt are mutually exclusive.', $path, $path));
        }
        if ($endNac === null && $endExt === null) {
            throw new ValidationException(sprintf('%s.endNac or %s.endExt is required.', $path, $path));
        }

        if ($endNac !== null) {
            $endNacEl = $doc->createElementNS(self::NFSE_NS, 'endNac');
            $endEl->appendChild($endNacEl);
            foreach (['cMun', 'CEP'] as $field) {
                $v = trim((string) ($endNac[$field] ?? ''));
                if ($v === '') {
                    throw new ValidationException(sprintf('%s.endNac.%s is required.', $path, $field));
                }
                self::appendText($doc, $endNacEl, $field, $v);
            }
        } else {
            $endExtEl = $doc->createElementNS(self::NFSE_NS, 'endExt');
            $endEl->appendChild($endExtEl);
            foreach (['cPais', 'cEndPost', 'xCidade', 'xEstProvReg'] as $field) {
                $v = trim((string) ($endExt[$field] ?? ''));
                if ($v === '') {
                    throw new ValidationException(sprintf('%s.endExt.%s is required.', $path, $field));
                }
                self::appendText($doc, $endExtEl, $field, $v);
            }
        }

        foreach (['xLgr', 'nro'] as $field) {
            $v = trim((string) ($end[$field] ?? ''));
            if ($v === '') {
                throw new ValidationException(sprintf('%s.%s is required.', $path, $field));
            }
            self::appendText($doc, $endEl, $field, $v);
        }

        $xCpl = trim((string) ($end['xCpl'] ?? ''));
        if ($xCpl !== '') {
            self::appendText($doc, $endEl, 'xCpl', $xCpl);
        }

        $xBairro = trim((string) ($end['xBairro'] ?? ''));
        if ($xBairro === '') {
            throw new ValidationException(sprintf('%s.xBairro is required.', $path));
        }
        self::appendText($doc, $endEl, 'xBairro', $xBairro);
    }

    /**
     * @param array<string, mixed> $serv
     */
    private static function appendServ(DOMDocument $doc, DOMElement $infDps, array $serv): void
    {
        $servEl = $doc->createElementNS(self::NFSE_NS, 'serv');
        $infDps->appendChild($servEl);

        $locPrest = is_array($serv['locPrest'] ?? null) ? $serv['locPrest'] : null;
        if ($locPrest === null) {
            throw new ValidationException('serv.locPrest is required.');
        }
        $locPrestEl = $doc->createElementNS(self::NFSE_NS, 'locPrest');
        $servEl->appendChild($locPrestEl);
        self::appendText($doc, $locPrestEl, 'cLocPrestacao', (string) ($locPrest['cLocPrestacao'] ?? ''));

        $cServ = is_array($serv['cServ'] ?? null) ? $serv['cServ'] : null;
        if ($cServ === null) {
            throw new ValidationException('serv.cServ is required.');
        }
        $cServEl = $doc->createElementNS(self::NFSE_NS, 'cServ');
        $servEl->appendChild($cServEl);

        self::appendText($doc, $cServEl, 'cTribNac', (string) ($cServ['cTribNac'] ?? ''));
        $cTribMun = (string) ($cServ['cTribMun'] ?? '');
        if (trim($cTribMun) !== '') {
            self::appendText($doc, $cServEl, 'cTribMun', $cTribMun);
        }
        self::appendText($doc, $cServEl, 'xDescServ', (string) ($cServ['xDescServ'] ?? ''));

        $atvEvento = is_array($serv['atvEvento'] ?? null) ? $serv['atvEvento'] : null;
        if ($atvEvento !== null) {
            self::appendAtvEvento($doc, $servEl, $atvEvento);
        }
    }

    /**
     * @param array<string, mixed> $atvEvento
     */
    private static function appendAtvEvento(DOMDocument $doc, DOMElement $servEl, array $atvEvento): void
    {
        $xNome = (string) ($atvEvento['xNome'] ?? '');
        $dtIni = (string) ($atvEvento['dtIni'] ?? '');
        $dtFim = (string) ($atvEvento['dtFim'] ?? '');

        foreach (['xNome' => $xNome, 'dtIni' => $dtIni, 'dtFim' => $dtFim] as $field => $value) {
            if (trim($value) === '') {
                throw new ValidationException(sprintf('serv.atvEvento.%s is required.', $field));
            }
        }

        $idAtvEvt = (string) ($atvEvento['idAtvEvt'] ?? '');
        $end = is_array($atvEvento['end'] ?? null) ? $atvEvento['end'] : null;
        $hasIdAtvEvt = trim($idAtvEvt) !== '';
        $hasEnd = $end !== null;

        if (!$hasIdAtvEvt && !$hasEnd) {
            throw new ValidationException('serv.atvEvento.idAtvEvt or serv.atvEvento.end is required.');
        }

        if ($hasIdAtvEvt && $hasEnd) {
            throw new ValidationException('serv.atvEvento.idAtvEvt and serv.atvEvento.end are mutually exclusive.');
        }

        $atvEventoEl = $doc->createElementNS(self::NFSE_NS, 'atvEvento');
        $servEl->appendChild($atvEventoEl);

        self::appendText($doc, $atvEventoEl, 'xNome', $xNome);
        self::appendText($doc, $atvEventoEl, 'dtIni', $dtIni);
        self::appendText($doc, $atvEventoEl, 'dtFim', $dtFim);

        if ($hasIdAtvEvt) {
            self::appendText($doc, $atvEventoEl, 'idAtvEvt', $idAtvEvt);
            return;
        }

        self::appendEventoEnd($doc, $atvEventoEl, $end ?? []);
    }

    /**
     * @param array<string, mixed> $end
     */
    private static function appendEventoEnd(DOMDocument $doc, DOMElement $parent, array $end): void
    {
        $cep = (string) ($end['CEP'] ?? '');
        $endExt = is_array($end['endExt'] ?? null) ? $end['endExt'] : null;
        $hasCep = trim($cep) !== '';
        $hasEndExt = $endExt !== null;

        if (!$hasCep && !$hasEndExt) {
            throw new ValidationException('serv.atvEvento.end.CEP or serv.atvEvento.end.endExt is required.');
        }

        if ($hasCep && $hasEndExt) {
            throw new ValidationException('serv.atvEvento.end.CEP and serv.atvEvento.end.endExt are mutually exclusive.');
        }

        foreach (['xLgr', 'nro', 'xBairro'] as $field) {
            if (trim((string) ($end[$field] ?? '')) === '') {
                throw new ValidationException(sprintf('serv.atvEvento.end.%s is required.', $field));
            }
        }

        $endEl = $doc->createElementNS(self::NFSE_NS, 'end');
        $parent->appendChild($endEl);

        if ($hasCep) {
            self::appendText($doc, $endEl, 'CEP', $cep);
        } else {
            $endExtEl = $doc->createElementNS(self::NFSE_NS, 'endExt');
            $endEl->appendChild($endExtEl);
            foreach (['cEndPost', 'xCidade', 'xEstProvReg'] as $field) {
                $v = (string) ($endExt[$field] ?? '');
                if (trim($v) === '') {
                    throw new ValidationException(sprintf('serv.atvEvento.end.endExt.%s is required.', $field));
                }
                self::appendText($doc, $endExtEl, $field, $v);
            }
        }

        foreach (['xLgr', 'nro', 'xCpl', 'xBairro'] as $field) {
            $v = (string) ($end[$field] ?? '');
            if (trim($v) !== '') {
                self::appendText($doc, $endEl, $field, $v);
            }
        }
    }

    /**
     * @param array<string, mixed> $valores
     */
    private static function appendValores(DOMDocument $doc, DOMElement $infDps, array $valores): void
    {
        $valEl = $doc->createElementNS(self::NFSE_NS, 'valores');
        $infDps->appendChild($valEl);

        $vServPrest = is_array($valores['vServPrest'] ?? null) ? $valores['vServPrest'] : null;
        if ($vServPrest === null) {
            throw new ValidationException('valores.vServPrest is required.');
        }
        $vServPrestEl = $doc->createElementNS(self::NFSE_NS, 'vServPrest');
        $valEl->appendChild($vServPrestEl);
        self::appendText($doc, $vServPrestEl, 'vServ', (string) ($vServPrest['vServ'] ?? ''));

        $trib = is_array($valores['trib'] ?? null) ? $valores['trib'] : null;
        if ($trib === null) {
            throw new ValidationException('valores.trib is required.');
        }
        $tribEl = $doc->createElementNS(self::NFSE_NS, 'trib');
        $valEl->appendChild($tribEl);

        $tribMun = is_array($trib['tribMun'] ?? null) ? $trib['tribMun'] : null;
        if ($tribMun === null) {
            throw new ValidationException('valores.trib.tribMun is required.');
        }
        $tribMunEl = $doc->createElementNS(self::NFSE_NS, 'tribMun');
        $tribEl->appendChild($tribMunEl);
        self::appendText($doc, $tribMunEl, 'tribISSQN', (string) ($tribMun['tribISSQN'] ?? ''));
        self::appendText($doc, $tribMunEl, 'tpRetISSQN', (string) ($tribMun['tpRetISSQN'] ?? ''));

        $totTrib = is_array($trib['totTrib'] ?? null) ? $trib['totTrib'] : null;
        if ($totTrib !== null) {
            $totTribEl = $doc->createElementNS(self::NFSE_NS, 'totTrib');
            $tribEl->appendChild($totTribEl);

            $vTotTrib = is_array($totTrib['vTotTrib'] ?? null) ? $totTrib['vTotTrib'] : null;
            if ($vTotTrib !== null) {
                $vTotTribEl = $doc->createElementNS(self::NFSE_NS, 'vTotTrib');
                $totTribEl->appendChild($vTotTribEl);

                foreach (['vTotTribFed', 'vTotTribEst', 'vTotTribMun'] as $field) {
                    $v = (string) ($vTotTrib[$field] ?? '');
                    if (trim($v) !== '') {
                        self::appendText($doc, $vTotTribEl, $field, $v);
                    }
                }
            }
        }
    }
}

