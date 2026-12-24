<?php

declare(strict_types=1);

namespace Tests\Unit\App\Service;

use App\Entity\Framework\AdditionalField;
use App\Entity\Framework\LsAssociation;
use App\Entity\Framework\LsDoc;
use App\Entity\Framework\LsItem;
use App\Repository\Framework\LsDocRepository;
use App\Service\ExcelExport;
use App\Service\ExcelImport;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ObjectRepository;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\Exception\HttpException;

class ExcelExportTest extends TestCase
{
    public function testMaxExportSizeDefaultMatchesRepositoryConstant(): void
    {
        $export = new ExcelExport($this->createStub(EntityManagerInterface::class));
        $reflection = new \ReflectionClass($export);
        $prop = $reflection->getProperty('maxExportSize');
        $this->assertSame(LsDocRepository::MAX_RESULTS, $prop->getValue($export));
    }

    public function testMaxExportSizeCustomValueIsUsed(): void
    {
        $export = new ExcelExport($this->createStub(EntityManagerInterface::class), 1000);
        $reflection = new \ReflectionClass($export);
        $prop = $reflection->getProperty('maxExportSize');
        $this->assertSame(1000, $prop->getValue($export));
    }

    public function testAssociationEndpointUrisSurviveSpreadsheetRoundTrip(): void
    {
        $doc = new LsDoc();
        $doc->setTitle('Nursing skills crosswalk');
        $doc->setUri('https://catalog.example/framework');

        $docRepo = $this->createStub(LsDocRepository::class);
        $docRepo->method('__call')->willReturnMap([['findOneByIdentifier', [$doc->getIdentifier()], $doc]]);
        $emptyRepo = $this->createStub(EntityRepository::class);

        $imported = [];
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturnCallback(
            static fn (string $class) => LsDoc::class === $class ? $docRepo : $emptyRepo
        );
        $em->method('persist')->willReturnCallback(static function (object $entity) use (&$imported): void {
            if ($entity instanceof LsAssociation) {
                $imported[] = [$entity->getOriginNodeUri(), $entity->getDestinationNodeUri(), $entity->getType()];
            }
        });

        $originUri = 'https://school.example/skills/clinical-communication';
        $destinationUri = 'https://training.example/skills/clinical-handoff';
        $type = LsAssociation::RELATED_TO;
        $associations = [
            [
                'originNodeUri' => $originUri,
                'originNodeIdentifier' => 'd13bf1ba-b859-4d60-8d25-8eac926c2c89',
                'destinationNodeUri' => $destinationUri,
                'destinationNodeIdentifier' => 'facc3928-ea2c-4a12-a4cc-eb5e4bc74240',
                'type' => $type,
            ],
            [
                'originNodeUri' => 'https://old-catalog.example/framework',
                'originNodeIdentifier' => $doc->getIdentifier(),
                'destinationNodeUri' => '',
                'destinationNodeIdentifier' => '1b61e35c-1ea9-418c-b38a-b101d70100fc',
                'type' => $type,
            ],
            [
                'originNodeUri' => 'urn:example:clinical-judgment',
                'originNodeIdentifier' => 'ac2a9631-1c03-4b75-9874-df75c451b7aa',
                'destinationNodeUri' => 'http://training.example/skills/clinical-judgment',
                'destinationNodeIdentifier' => 'cf161db4-d260-4992-ac27-c8f8bddbb488',
                'type' => $type,
            ],
        ];

        $spreadsheet = new Spreadsheet();
        (new ExcelExport($em))->generateExcelFile($doc, ['_' => ['children' => []]], $associations, [], $spreadsheet);
        $associationSheet = $spreadsheet->getSheetByName('CF Association');
        $this->assertNotNull($associationSheet);
        $exported = [$associationSheet->getCell('B2')->getValue(), $associationSheet->getCell('F2')->getValue()];

        $file = tempnam(sys_get_temp_dir(), 'opensalt_excel_test_');
        $this->assertNotFalse($file);
        try {
            (new Xlsx($spreadsheet))->save($file);
            (new ExcelImport($em))->importExcel($file);
        } finally {
            unlink($file);
            $spreadsheet->disconnectWorksheets();
        }

        $this->assertSame(
            [
                [$originUri, $destinationUri],
                [
                    [$originUri, $destinationUri, $type],
                    [$doc->getUri(), 'data:text/x-ref-unresolved,1b61e35c-1ea9-418c-b38a-b101d70100fc', $type],
                    ['data:text/x-ref-unresolved,ac2a9631-1c03-4b75-9874-df75c451b7aa', 'http://training.example/skills/clinical-judgment', $type],
                ],
            ],
            [$exported, $imported]
        );
    }

    public function testExportThrowsHttpExceptionWhenCountExceedsMax(): void
    {
        $query = $this->createMock(Query::class);
        $query->method('getSingleScalarResult')->willReturn('60000');

        $qb = $this->createMock(QueryBuilder::class);
        $qb->method('select')->willReturnSelf();
        $qb->method('where')->willReturnSelf();
        $qb->method('setParameter')->willReturnSelf();
        $qb->method('getQuery')->willReturn($query);

        $lsItemRepo = $this->createMock(EntityRepository::class);
        $lsItemRepo->method('createQueryBuilder')->willReturn($qb);

        $lsDocRepo = $this->createMock(LsDocRepository::class);
        $additionalFieldRepo = $this->createMock(ObjectRepository::class);
        $additionalFieldRepo->method('findBy')->willReturn([]);

        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')
            ->willReturnCallback(function (string $class) use ($additionalFieldRepo, $lsItemRepo, $lsDocRepo) {
                return match ($class) {
                    AdditionalField::class => $additionalFieldRepo,
                    LsItem::class => $lsItemRepo,
                    LsDoc::class => $lsDocRepo,
                    default => $this->createMock(EntityRepository::class),
                };
            });

        $export = new ExcelExport($em, 50000);

        $doc = $this->createMock(LsDoc::class);
        $doc->method('getId')->willReturn(1);

        $this->expectException(HttpException::class);
        $export->exportExcelFile($doc);
    }

    public function testExportHttpExceptionHas413StatusCode(): void
    {
        $query = $this->createMock(Query::class);
        $query->method('getSingleScalarResult')->willReturn('100000');

        $qb = $this->createMock(QueryBuilder::class);
        $qb->method('select')->willReturnSelf();
        $qb->method('where')->willReturnSelf();
        $qb->method('setParameter')->willReturnSelf();
        $qb->method('getQuery')->willReturn($query);

        $lsItemRepo = $this->createMock(EntityRepository::class);
        $lsItemRepo->method('createQueryBuilder')->willReturn($qb);

        $lsDocRepo = $this->createMock(LsDocRepository::class);
        $additionalFieldRepo = $this->createMock(ObjectRepository::class);
        $additionalFieldRepo->method('findBy')->willReturn([]);

        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')
            ->willReturnCallback(function (string $class) use ($additionalFieldRepo, $lsItemRepo, $lsDocRepo) {
                return match ($class) {
                    AdditionalField::class => $additionalFieldRepo,
                    LsItem::class => $lsItemRepo,
                    LsDoc::class => $lsDocRepo,
                    default => $this->createMock(EntityRepository::class),
                };
            });

        $export = new ExcelExport($em, 50000);

        $doc = $this->createMock(LsDoc::class);
        $doc->method('getId')->willReturn(1);

        try {
            $export->exportExcelFile($doc);
            $this->fail('Expected HttpException was not thrown');
        } catch (HttpException $e) {
            $this->assertSame(413, $e->getStatusCode());
            $this->assertStringContainsString('Export exceeds maximum', $e->getMessage());
        }
    }
}
