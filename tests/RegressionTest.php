<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use wise\plugin\scanner\PluginMetadata;
use wise\rag\cache\CachedEmbeddingClient;
use wise\rag\contract\EmbeddingCacheInterface;
use wise\rag\contract\EmbeddingInterface;
use wise\wiki\dto\CompileOutput;use wise\rag\exception\RagException;
use wise\rag\model\KnowledgeBase;
use wise\rag\parser\ParserRegistry;
use wise\rag\source\AttachmentSource;
use wise\rag\source\TableSource;
use wise\rag\support\KnowledgeVisibility;
use wise\wiki\compile\OutputValidator;
use wise\wiki\model\WikiSpace;

final class WiseRagRegressionTest extends TestCase
{
    public function testVisibilityFailClosedForPrivateWithoutOwner(): void
    {
        $kb = new KnowledgeBase();
        $kb->setAttr('visibility', KnowledgeBase::VISIBILITY_PRIVATE);
        $kb->setAttr('owner_type', 'admin');
        $kb->setAttr('owner_id', 0);

        $this->assertFalse(KnowledgeVisibility::isVisible($kb, ['type' => 'admin', 'id' => 1]));
        $this->assertFalse(KnowledgeVisibility::isVisible($kb, ['type' => 'admin', 'id' => 0]));
    }

    public function testVisibilityOwnerAndPublicAndSystem(): void
    {
        $kb = new KnowledgeBase();
        $kb->setAttr('visibility', KnowledgeBase::VISIBILITY_PRIVATE);
        $kb->setAttr('owner_type', 'admin');
        $kb->setAttr('owner_id', 7);
        $this->assertTrue(KnowledgeVisibility::isVisible($kb, ['type' => 'admin', 'id' => 7]));
        $this->assertFalse(KnowledgeVisibility::isVisible($kb, ['type' => 'admin', 'id' => 8]));
        $this->assertFalse(KnowledgeVisibility::isVisible($kb, ['type' => 'member', 'id' => 7]));

        $public = new KnowledgeBase();
        $public->setAttr('visibility', KnowledgeBase::VISIBILITY_PUBLIC);
        $public->setAttr('owner_type', 'admin');
        $public->setAttr('owner_id', 7);
        $this->assertTrue(KnowledgeVisibility::isVisible($public, ['type' => 'admin', 'id' => 0]));

        $system = new KnowledgeBase();
        $system->setAttr('visibility', KnowledgeBase::VISIBILITY_PRIVATE);
        $system->setAttr('owner_type', 'system');
        $system->setAttr('owner_id', 0);
        $this->assertTrue(KnowledgeVisibility::isVisible($system, ['type' => 'admin', 'id' => 0]));
    }

    public function testTenantRequiresOwnerMatch(): void
    {
        $kb = new KnowledgeBase();
        $kb->setAttr('visibility', KnowledgeBase::VISIBILITY_TENANT);
        $kb->setAttr('owner_type', 'admin');
        $kb->setAttr('owner_id', 3);
        $this->assertTrue(KnowledgeVisibility::isVisible($kb, ['type' => 'admin', 'id' => 3]));
        $this->assertFalse(KnowledgeVisibility::isVisible($kb, ['type' => 'admin', 'id' => 4]));
    }

    public function testParserRegistryEnforcesMaxFileSize(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'rag_');
        file_put_contents($file, str_repeat('a', 32));

        try {
            $registry = new ParserRegistry(['text/plain' => \wise\rag\parser\TextParser::class], 8);
            $this->expectException(RagException::class);
            $registry->parse($file, 'text/plain');
        } finally {
            @unlink($file);
        }
    }

    public function testAttachmentSourceRejectsTraversalAndOutsideAbsolute(): void
    {
        $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'rag_att_' . bin2hex(random_bytes(4));
        mkdir($root, 0777, true);
        file_put_contents($root . '/inside.txt', 'ok');
        $outside = tempnam(sys_get_temp_dir(), 'rag_out_');
        file_put_contents($outside, 'secret');

        $source = new class('att', ['storage_root' => $root], null) extends AttachmentSource {
            public function resolveRow(array $row, string $root): ?string
            {
                return $this->resolveLocalPath($row, $root);
            }
        };

        try {
            $this->assertSame(realpath($root . '/inside.txt'), $source->resolveRow(['object_name' => 'inside.txt'], $root));
            $this->assertNull($source->resolveRow(['object_name' => '../' . basename($outside)], $root));
            $this->assertNull($source->resolveRow(['object_name' => $outside], $root));
        } finally {
            @unlink($root . '/inside.txt');
            @rmdir($root);
            @unlink($outside);
        }
    }

    public function testTableSourceSkipsSensitiveColumnsInDefaultMode(): void
    {
        $source = new class('tbl', [], null) extends TableSource {
            public function text(array $row): string
            {
                return $this->composeText($row, []);
            }
        };

        $text = $source->text([
            'id'          => 1,
            'name'        => 'A100',
            'password'    => 'hash',
            'api_key'     => 'sk-xxx',
            'description' => '250W',
        ]);

        $this->assertStringContainsString('name：A100', $text);
        $this->assertStringContainsString('description：250W', $text);
        $this->assertStringNotContainsString('password', $text);
        $this->assertStringNotContainsString('api_key', $text);
    }

    public function testCachedEmbeddingKeyIncludesProvider(): void
    {
        $inner = new class implements EmbeddingInterface {
            public function embed(array $texts, array $options = []): array
            {
                return array_fill(0, count($texts), [1.0, 2.0]);
            }
            public function getDimension(): int { return 2; }
            public function getModel(): string { return 'm'; }
            public function getName(): string { return 'prov'; }
        };
        $cache = new class implements EmbeddingCacheInterface {
            public array $keys = [];
            public function get(string $hash, string $model): ?array { return null; }
            public function put(string $hash, string $model, array $vector): void { $this->keys[] = $model; }
            public function getName(): string { return 'fake'; }
        };

        $client = new CachedEmbeddingClient($inner, $cache);
        $client->embed(['hello']);
        $this->assertSame(['prov|m'], $cache->keys);
    }

    public function testAiSchemaRoundTripsThroughPluginMetadata(): void
    {
        $meta = PluginMetadata::fromArray([
            'name'      => 'demo',
            'version'   => '1.0.0',
            'ai_schema' => ['knowledge_kb_key' => 'docs', 'knowledge_sources' => [['key' => 'faq']]],
        ]);

        $this->assertSame('docs', $meta->getAiSchema()['knowledge_kb_key'] ?? '');
        $this->assertSame('faq', $meta->toArray()['ai_schema']['knowledge_sources'][0]['key'] ?? '');
        $this->assertSame('docs', $meta->toManifest()['ai_schema']['knowledge_kb_key'] ?? '');
    }

    public function testOutputValidatorRejectsOverlongMarkdown(): void
    {
        $space = new WikiSpace();
        $space->setAttr('compile_policy', '');
        $output = new CompileOutput(
            '标题',
            'slug',
            'topic',
            '摘要',
            str_repeat('a', 20001)
        );

        $result = (new OutputValidator())->validate($output, [], $space);
        $this->assertFalse($result->ok);
        $this->assertTrue(in_array('正文超长', array_map(static fn (string $e): string => str_starts_with($e, '正文超长') ? '正文超长' : $e, $result->errors), true));
    }
}
