<?php

declare(strict_types=1);

namespace Newlandpe\VanillaMinecarts\Tests;

use Generator;
use Golem\Attribute\FreshWorld;
use Golem\TestCase;
use Newlandpe\VanillaMinecarts\entity\ChestMinecart;
use Newlandpe\VanillaMinecarts\entity\HopperMinecart;
use Newlandpe\VanillaMinecarts\entity\Minecart;
use Newlandpe\VanillaMinecarts\entity\TntMinecart;
use Newlandpe\VanillaMinecarts\item\ChestMinecartItem;
use Newlandpe\VanillaMinecarts\item\HopperMinecartItem;
use Newlandpe\VanillaMinecarts\item\TntMinecartItem;
use pocketmine\block\VanillaBlocks;
use pocketmine\data\bedrock\block\BlockLegacyMetadata;
use pocketmine\inventory\CreativeInventory;
use pocketmine\item\Item;
use pocketmine\item\StringToItemParser;
use pocketmine\item\VanillaItems;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\convert\TypeConverter;

#[FreshWorld]
final class MinecartItemsTest extends MinecartTestCase{

	public function testMinecartItemsRegistrationAndRoundTrip() : void{
		$tc = TypeConverter::getInstance();
		$creative = CreativeInventory::getInstance();
		$mcGroup = null;
		foreach($creative->getAllEntries() as $entry){
			if($entry->getItem()->equals(VanillaItems::MINECART(), false, false)){
				$mcGroup = $entry->getGroup();
				break;
			}
		}
		$this->assertNotNull($mcGroup, "Vanilla minecart must be in CreativeInventory");

		$cases = [
			[ChestMinecartItem::class, ["chest_minecart", "minecart_with_chest"], 392],
			[HopperMinecartItem::class, ["hopper_minecart", "minecart_with_hopper"], 536],
			[TntMinecartItem::class, ["tnt_minecart", "minecart_with_tnt"], 535],
		];

		foreach($cases as [$class, $aliases, $expectedNetId]){
			$class::register(); // idempotent check
			$item = $class::create();
			$this->assertSame(1, $item->getMaxStackSize(), "$class max stack size");

			foreach($aliases as $alias){
				$parsed = StringToItemParser::getInstance()->parse($alias);
				$this->assertNotNull($parsed, "StringToItemParser parses $alias");
				$this->assertTrue($parsed->equals($item), "$alias resolves to $class");
			}

			$net = $tc->coreItemStackToNet($item);
			$back = $tc->netItemStackToCore($net);
			$this->assertSame($expectedNetId, $net->getId(), "$class network item id");
			$this->assertInstanceOf($class, $back);
			$this->assertTrue($back->equals($item));

			$fromNbt = Item::nbtDeserialize($item->nbtSerialize());
			$this->assertInstanceOf($class, $fromNbt);
			$this->assertTrue($fromNbt->equals($item));

			$this->assertTrue($creative->contains($item), "$class is in CreativeInventory");
			$itemGroup = null;
			foreach($creative->getAllEntries() as $entry){
				if($entry->getItem()->equals($item, false, false)){
					$itemGroup = $entry->getGroup();
					break;
				}
			}
			$this->assertSame($mcGroup, $itemGroup, "$class creative group matches minecart");
		}
	}

	public function testShapelessCraftingRecipesRegistered() : void{
		$crafting = $this->server()->getCraftingManager();
		foreach([ChestMinecartItem::create(), HopperMinecartItem::create(), TntMinecartItem::create()] as $item){
			$found = false;
			foreach($crafting->matchRecipeByOutputs([$item]) as $recipe){
				$found = true;
				break;
			}
			$this->assertTrue($found, "CraftingManager resolves recipe for " . $item->getName());
		}
	}

	public function testPlayerPlacesAllMinecartTypesOnRails() : Generator{
		$world = $this->world();
		$this->prepareChunks($world, 0, 12, 0, 4);
		$steve = yield $this->spawnPlayer("Steve");

		$cases = [
			[VanillaItems::MINECART(), Minecart::class, 2, false],
			[ChestMinecartItem::create(), ChestMinecart::class, 4, true],
			[HopperMinecartItem::create(), HopperMinecart::class, 6, true],
			[TntMinecartItem::create(), TntMinecart::class, 8, true],
		];

		foreach($cases as [$item, $entityClass, $offsetX, $expectedReturn]){
			$railPos = new Vector3($offsetX, 64, 2);
			$world->setBlock($railPos, VanillaBlocks::RAIL()->setShape(BlockLegacyMetadata::RAIL_STRAIGHT_EAST_WEST));

			$steve->teleport($railPos->add(0.5, 0.0, 1.5));
			$steve->hold(clone $item);
			$this->assertSame($expectedReturn, $steve->interactBlock($railPos, Facing::UP), "Placing $entityClass on rail");

			yield $this->wait(1);
			$found = false;
			foreach($world->getEntities() as $entity){
				if($entity instanceof $entityClass && $entity->getLocation()->distance($railPos->add(0.5, 0.0625, 0.5)) < 1.0){
					$found = true;
					break;
				}
			}
			$this->assertTrue($found, "$entityClass spawned on rail");
			$this->assertTrue($steve->player()->getInventory()->getItemInHand()->isNull(), "Item consumed in survival");
		}
	}

	public function testNonMinecartItemOnNonRailIsIgnored() : Generator{
		$world = $this->world();
		$this->prepareChunks($world, 0, 6, 0, 4);
		$steve = yield $this->spawnPlayer("Steve");
		$stonePos = new Vector3(2, 64, 2);
		$world->setBlock($stonePos, VanillaBlocks::STONE());
		$steve->teleport($stonePos->add(0.5, 0.0, 1.5));
		$steve->hold(VanillaItems::STICK());
		$before = count($world->getEntities());

		$steve->interactBlock($stonePos, Facing::UP);
		yield $this->wait(1);

		$this->assertSame($before, count($world->getEntities()));
		$this->assertTrue($steve->player()->getInventory()->getItemInHand()->equals(VanillaItems::STICK()));
	}
}
