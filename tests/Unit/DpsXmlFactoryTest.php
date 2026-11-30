<?php

declare(strict_types=1);

namespace SefinSdk\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SefinSdk\Exception\ValidationException;
use SefinSdk\Support\DpsXmlFactory;

final class DpsXmlFactoryTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private static function basePayload(): array
    {
        return [
            'infDPS' => [
                'tpAmb' => 2,
                'dhEmi' => '2026-06-30T08:54:02+00:00',
                'verAplic' => 'TSPD_1.0.1',
                'serie' => '1',
                'nDPS' => '1',
                'dCompet' => '2026-06-30',
                'tpEmit' => 1,
                'cLocEmi' => '3304557',
                'prest' => [
                    'CNPJ' => '34265017000192',
                    'regTrib' => ['opSimpNac' => 1, 'regEspTrib' => 0],
                ],
                'serv' => [
                    'locPrest' => ['cLocPrestacao' => '3304557'],
                    'cServ' => [
                        'cTribNac' => '120801',
                        'cTribMun' => '001',
                        'xDescServ' => 'INSCRIÇÃO PARA CONGRESSO',
                    ],
                    'atvEvento' => [
                        'xNome' => '58° CONGRESSO BRASILEIRO DE PATOLOGIA CLÍNICA',
                        'dtIni' => '2026-09-01',
                        'dtFim' => '2026-09-05',
                        'end' => [
                            'CEP' => '20040020',
                            'xLgr' => 'Av. Churchill',
                            'nro' => '94',
                            'xBairro' => 'Centro',
                        ],
                    ],
                ],
                'valores' => [
                    'vServPrest' => ['vServ' => '8560.00'],
                    'trib' => [
                        'tribMun' => ['tribISSQN' => 1, 'tpRetISSQN' => 1],
                    ],
                ],
            ],
        ];
    }

    public function testFromArrayIncludesAtvEventoForItem12Service(): void
    {
        $xml = DpsXmlFactory::fromArray(self::basePayload());

        self::assertStringContainsString('<atvEvento>', $xml);
        self::assertStringContainsString('<xNome>58° CONGRESSO BRASILEIRO DE PATOLOGIA CLÍNICA</xNome>', $xml);
        self::assertStringContainsString('<dtIni>2026-09-01</dtIni>', $xml);
        self::assertStringContainsString('<dtFim>2026-09-05</dtFim>', $xml);
        self::assertStringContainsString('<CEP>20040020</CEP>', $xml);
        self::assertStringContainsString('<xLgr>Av. Churchill</xLgr>', $xml);
    }

    public function testFromArraySupportsIdAtvEvtInsteadOfEnd(): void
    {
        $payload = self::basePayload();
        unset($payload['infDPS']['serv']['atvEvento']['end']);
        $payload['infDPS']['serv']['atvEvento']['idAtvEvt'] = 'EVT-2026-001';

        $xml = DpsXmlFactory::fromArray($payload);

        self::assertStringContainsString('<idAtvEvt>EVT-2026-001</idAtvEvt>', $xml);
        self::assertStringNotContainsString('<CEP>', $xml);
    }

    public function testFromArrayOmitsFinNfseWhenAbsent(): void
    {
        $xml = DpsXmlFactory::fromArray(self::basePayload());

        self::assertStringNotContainsString('<finNFSe>', $xml);
        self::assertMatchesRegularExpression(
            '/<tpEmit>1<\/tpEmit><cLocEmi>3304557<\/cLocEmi>/',
            $xml
        );
    }

    public function testFromArrayWritesFinNfseBetweenTpEmitAndCLocEmi(): void
    {
        $payload = self::basePayload();
        $payload['infDPS']['finNFSe'] = 0;

        $xml = DpsXmlFactory::fromArray($payload);

        self::assertMatchesRegularExpression(
            '/<tpEmit>1<\/tpEmit><finNFSe>0<\/finNFSe><cLocEmi>3304557<\/cLocEmi>/',
            $xml
        );
    }

    public function testFromArrayOmitsFinNfseWhenEmpty(): void
    {
        $payload = self::basePayload();
        $payload['infDPS']['finNFSe'] = null;

        $xml = DpsXmlFactory::fromArray($payload);
        self::assertStringNotContainsString('<finNFSe>', $xml);

        $payload['infDPS']['finNFSe'] = '   ';
        $xml = DpsXmlFactory::fromArray($payload);
        self::assertStringNotContainsString('<finNFSe>', $xml);
    }

    public function testFromArrayDefaultsIndDestOnRestrictedProduction(): void
    {
        $xml = DpsXmlFactory::fromArray(self::basePayload());

        self::assertMatchesRegularExpression(
            '/<\/prest><indDest>0<\/indDest><serv>/',
            $xml
        );
    }

    public function testFromArrayOmitsIndDestWhenAbsentInProduction(): void
    {
        $payload = self::basePayload();
        $payload['infDPS']['tpAmb'] = 1;

        $xml = DpsXmlFactory::fromArray($payload);

        self::assertStringNotContainsString('<indDest>', $xml);
        self::assertMatchesRegularExpression(
            '/<\/prest><serv>/',
            $xml
        );
    }

    public function testFromArrayWritesIndDestBeforeServ(): void
    {
        $payload = self::basePayload();
        $payload['infDPS']['indDest'] = 0;

        $xml = DpsXmlFactory::fromArray($payload);

        self::assertMatchesRegularExpression(
            '/<\/prest><indDest>0<\/indDest><serv>/',
            $xml
        );
        self::assertStringNotContainsString('<dest>', $xml);
    }

    public function testFromArrayWritesDestWhenIndDestIsOne(): void
    {
        $payload = self::basePayload();
        $payload['infDPS']['indDest'] = 1;
        $payload['infDPS']['dest'] = [
            'CPF' => '06094566360',
            'xNome' => 'CAIO CESAR PONTE',
            'end' => [
                'endNac' => ['cMun' => '2304400', 'CEP' => '60115171'],
                'xLgr' => 'Carlos Vasconcelos',
                'nro' => '2427',
                'xBairro' => 'Aldeota',
            ],
            'email' => 'caio.cesar@itarget.com.br',
        ];

        $xml = DpsXmlFactory::fromArray($payload);

        self::assertMatchesRegularExpression(
            '/<indDest>1<\/indDest><dest><CPF>06094566360<\/CPF><xNome>CAIO CESAR PONTE<\/xNome><end><endNac><cMun>2304400<\/cMun><CEP>60115171<\/CEP><\/endNac><xLgr>Carlos Vasconcelos<\/xLgr><nro>2427<\/nro><xBairro>Aldeota<\/xBairro><\/end><email>caio\.cesar@itarget\.com\.br<\/email><\/dest><serv>/',
            $xml
        );
    }

    public function testFromArrayRejectsDestWithoutIndDestOne(): void
    {
        $payload = self::basePayload();
        $payload['infDPS']['indDest'] = 0;
        $payload['infDPS']['dest'] = ['CPF' => '06094566360', 'xNome' => 'CAIO CESAR PONTE'];

        $this->expectException(ValidationException::class);
        DpsXmlFactory::fromArray($payload);
    }

    public function testFromArrayRejectsIndDestOneWithoutDest(): void
    {
        $payload = self::basePayload();
        $payload['infDPS']['indDest'] = 1;

        $this->expectException(ValidationException::class);
        DpsXmlFactory::fromArray($payload);
    }

    public function testFromArrayOmitsRegApTribSnWhenNotOptante(): void
    {
        $xml = DpsXmlFactory::fromArray(self::basePayload());

        self::assertStringNotContainsString('<regApTribSN>', $xml);
        self::assertMatchesRegularExpression(
            '/<opSimpNac>1<\/opSimpNac><regEspTrib>0<\/regEspTrib>/',
            $xml
        );
    }

    public function testFromArrayWritesRegApTribSnForMeEpp(): void
    {
        $payload = self::basePayload();
        $payload['infDPS']['prest']['regTrib'] = [
            'opSimpNac' => 3,
            'regApTribSN' => 1,
            'regEspTrib' => 0,
        ];

        $xml = DpsXmlFactory::fromArray($payload);

        self::assertMatchesRegularExpression(
            '/<opSimpNac>3<\/opSimpNac><regApTribSN>1<\/regApTribSN><regEspTrib>0<\/regEspTrib>/',
            $xml
        );
    }

    public function testFromArrayRejectsMeEppWithoutRegApTribSn(): void
    {
        $payload = self::basePayload();
        $payload['infDPS']['prest']['regTrib']['opSimpNac'] = 3;

        $this->expectException(ValidationException::class);
        DpsXmlFactory::fromArray($payload);
    }

    public function testFromArrayRejectsRegApTribSnWhenNotMeEpp(): void
    {
        $payload = self::basePayload();
        $payload['infDPS']['prest']['regTrib']['regApTribSN'] = 1;

        $this->expectException(ValidationException::class);
        DpsXmlFactory::fromArray($payload);
    }

    public function testFromArrayRejectsRegApTribSnOneWithSpecialTaxRegime(): void
    {
        $payload = self::basePayload();
        $payload['infDPS']['prest']['regTrib'] = [
            'opSimpNac' => 3,
            'regApTribSN' => 1,
            'regEspTrib' => 6,
        ];

        $this->expectException(ValidationException::class);
        DpsXmlFactory::fromArray($payload);
    }
}
