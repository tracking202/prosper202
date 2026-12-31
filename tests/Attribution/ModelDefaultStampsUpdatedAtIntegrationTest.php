<?php

declare(strict_types=1);

namespace Tests\Attribution;

use PHPUnit\Framework\TestCase;
use Prosper202\Attribution\ModelConfig;
use Prosper202\Attribution\ModelRepository;
use Prosper202\Attribution\ModelType;
use Tests\Attribution\Support\AttributionDatabase;

/**
 * Making a model the default takes the flag from the one that had it, and
 * that change stamps the model it is taken from; a model that was not the
 * default is left as it was.
 *
 * @group integration
 */
final class ModelDefaultStampsUpdatedAtIntegrationTest extends TestCase
{
    use AttributionDatabase;

    public function testTheModelThatLosesTheDefaultIsStamped(): void
    {
        $previous = $this->defaultModelId();
        $bystander = $this->addModel('Linear', ModelType::LINEAR);
        self::fixture('UPDATE 202_attribution_models SET updated_at = 1 WHERE user_id = 1');

        $repository = new ModelRepository($this->conn);
        $new = $repository->insert(
            1,
            'First touch',
            'first-touch',
            ModelType::FIRST_TOUCH,
            ModelConfig::normalize(ModelType::FIRST_TOUCH, []),
            30,
            'active',
            true
        );

        self::assertNull(self::scalar("SELECT is_default FROM 202_attribution_models WHERE model_id = $previous"));
        self::assertGreaterThan(1, (int) self::scalar(
            "SELECT updated_at FROM 202_attribution_models WHERE model_id = $previous"
        ));
        self::assertSame(1, (int) self::scalar(
            "SELECT updated_at FROM 202_attribution_models WHERE model_id = $bystander"
        ));

        self::fixture("UPDATE 202_attribution_models SET updated_at = 1 WHERE model_id <> $new");
        $repository->update(
            1,
            $new,
            'First touch',
            'first-touch',
            ModelType::FIRST_TOUCH,
            ModelConfig::normalize(ModelType::FIRST_TOUCH, []),
            30,
            'active',
            true,
            false
        );
        self::assertSame(
            '1',
            (string) self::scalar("SELECT MAX(updated_at) FROM 202_attribution_models WHERE model_id <> $new"),
            'saving the default again takes the flag from no one'
        );
    }
}
