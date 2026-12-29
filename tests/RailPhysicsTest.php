<?php

declare(strict_types=1);

namespace Newlandpe\VanillaMinecarts\Tests;

use Generator;
use Golem\Attribute\FreshWorld;
use Golem\TestCase;
use Newlandpe\VanillaMinecarts\entity\AbstractMinecart;
use Newlandpe\VanillaMinecarts\entity\ChestMinecart;
use Newlandpe\VanillaMinecarts\entity\HopperMinecart;
use Newlandpe\VanillaMinecarts\entity\Minecart;
use Newlandpe\VanillaMinecarts\entity\TntMinecart;
use pocketmine\block\DetectorRail;
use pocketmine\block\utils\RailConnectionInfo;
use pocketmine\block\VanillaBlocks;
use pocketmine\data\bedrock\block\BlockLegacyMetadata;
use pocketmine\entity\EntityFactory;
use pocketmine\entity\Location;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataFlags;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataProperties;
use pocketmine\world\World;

#[FreshWorld]
final class RailPhysicsTest extends MinecartTestCase{

	private function buildPlatform(World $world, int $minX, int $maxX, int $minZ, int $maxZ, int $y = 63) : void{
		$this->prepareChunks($world, $minX, $maxX, $minZ, $maxZ, $y, $y + 5);
	}

	public function testRailExitsOffsetAndYawHelpers() : void{
		$allShapes = [
			BlockLegacyMetadata::RAIL_STRAIGHT_NORTH_SOUTH,
			BlockLegacyMetadata::RAIL_STRAIGHT_EAST_WEST,
			BlockLegacyMetadata::RAIL_ASCENDING_EAST,
			BlockLegacyMetadata::RAIL_ASCENDING_WEST,
			BlockLegacyMetadata::RAIL_ASCENDING_NORTH,
			BlockLegacyMetadata::RAIL_ASCENDING_SOUTH,
			BlockLegacyMetadata::RAIL_CURVE_SOUTHEAST,
			BlockLegacyMetadata::RAIL_CURVE_SOUTHWEST,
			BlockLegacyMetadata::RAIL_CURVE_NORTHWEST,
			BlockLegacyMetadata::RAIL_CURVE_NORTHEAST,
		];
		$this->assertCount(10, $allShapes);
		$this->assertCount(6, RailConnectionInfo::CONNECTIONS);

		foreach([
			BlockLegacyMetadata::RAIL_ASCENDING_EAST => [1, 1, 0],
			BlockLegacyMetadata::RAIL_ASCENDING_WEST => [-1, 1, 0],
			BlockLegacyMetadata::RAIL_ASCENDING_NORTH => [0, 1, -1],
			BlockLegacyMetadata::RAIL_ASCENDING_SOUTH => [0, 1, 1],
		] as $shape => $expectedHigh){
			[$low, $high] = AbstractMinecart::railExits($shape);
			$this->assertSame(0, $low[1]);
			$this->assertSame($expectedHigh, $high);
		}

		foreach([
			BlockLegacyMetadata::RAIL_CURVE_SOUTHEAST => [[0, 0, 1], [1, 0, 0]],
			BlockLegacyMetadata::RAIL_CURVE_SOUTHWEST => [[0, 0, 1], [-1, 0, 0]],
			BlockLegacyMetadata::RAIL_CURVE_NORTHWEST => [[0, 0, -1], [-1, 0, 0]],
			BlockLegacyMetadata::RAIL_CURVE_NORTHEAST => [[0, 0, -1], [1, 0, 0]],
		] as $shape => $expected){
			$this->assertSame($expected, AbstractMinecart::railExits($shape));
		}

		$cart = new Minecart(new Location(0.5, 64.0625, 0.5, $this->world(), 0.0, 0.0));
		$this->assertTrue($cart->getOffsetPosition(new Vector3(1.0, 64.0625, 1.0))->equals(new Vector3(1.0, 64.4125, 1.0)));
		$cart->close();

		foreach([
			[BlockLegacyMetadata::RAIL_STRAIGHT_EAST_WEST, 0.0],
			[BlockLegacyMetadata::RAIL_STRAIGHT_NORTH_SOUTH, 90.0],
			[BlockLegacyMetadata::RAIL_CURVE_SOUTHEAST, 315.0],
			[BlockLegacyMetadata::RAIL_CURVE_SOUTHWEST, 225.0],
			[BlockLegacyMetadata::RAIL_CURVE_NORTHWEST, 135.0],
			[BlockLegacyMetadata::RAIL_CURVE_NORTHEAST, 45.0],
		] as [$shape, $expectedYaw]){
			$actual = AbstractMinecart::yawForRail(VanillaBlocks::RAIL()->setShape($shape));
			$this->assertLessThan(0.001, abs($actual - $expectedYaw), "yaw for shape $shape");
		}
	}

	public function testStationaryMinecartsStayOnBlocksAfterNbtReload() : Generator{
		$world = $this->world();
		$this->buildPlatform($world, 0, 12, 0, 4);

		$classes = [Minecart::class, ChestMinecart::class, HopperMinecart::class, TntMinecart::class];
		$reloaded = [];
		foreach($classes as $i => $class){
			$x = 2 + $i * 2;
			$orig = new $class(new Location($x + 0.5, 64.0, 2.5, $world, 0.0, 0.0));
			$nbt = $orig->saveNBT();
			$orig->close();

			$copy = EntityFactory::getInstance()->createFromData($world, $nbt);
			$this->assertInstanceOf($class, $copy);
			$copy->spawnToAll();

			$this->assertTrue($copy->hasNoClientPredictions(), "$class disables client predictions on reload");
			/** @var array<int, \pocketmine\network\mcpe\protocol\types\entity\MetadataProperty> $meta */
			$meta = (new \ReflectionMethod(\pocketmine\entity\Entity::class, "getAllNetworkData"))->invoke($copy);
			$flags = isset($meta[EntityMetadataProperties::FLAGS]) ? $meta[EntityMetadataProperties::FLAGS]->getValue() : 0;
			$this->assertTrue(($flags & (1 << EntityMetadataFlags::NO_AI)) !== 0, "$class sets NO_AI flag");
			$this->assertTrue(($flags & (1 << EntityMetadataFlags::AFFECTED_BY_GRAVITY)) === 0, "$class leaves AFFECTED_BY_GRAVITY unset");
			$reloaded[] = $copy;
		}

		yield $this->wait(15);
		foreach($reloaded as $cart){
			$this->assertGreaterThan(63.9, $cart->getLocation()->y, $cart::class . " did not fall through solid block");
		}
	}

	public function testPoweredAndUnpoweredRailsControlSpeed() : Generator{
		$world = $this->world();
		$this->buildPlatform($world, -1, 10, 0, 2);
		$world->setBlockAt(0, 64, 1, VanillaBlocks::STONE(), false);
		for($x = 1; $x <= 4; ++$x){
			$world->setBlockAt($x, 64, 1, VanillaBlocks::POWERED_RAIL()->setShape(BlockLegacyMetadata::RAIL_STRAIGHT_EAST_WEST)->setPowered(true), false);
		}
		for($x = 5; $x <= 8; ++$x){
			$world->setBlockAt($x, 64, 1, VanillaBlocks::POWERED_RAIL()->setShape(BlockLegacyMetadata::RAIL_STRAIGHT_EAST_WEST)->setPowered(false), false);
		}

		$cart = new Minecart(new Location(1.5, 64.0625, 1.5, $world, 0.0, 0.0));
		$cart->spawnToAll();

		yield $this->waitUntil(fn() => $cart->getLocation()->x >= 5.0, 60, "powered rail launches cart from wall");
		yield $this->wait(15);
		$this->assertLessThan(0.01, abs($cart->getMotion()->x), "unpowered rail brakes cart");
		$this->assertGreaterThan(5.0, $cart->getLocation()->x);
	}

	public function testAscendingSlopesAndBlockedExit() : Generator{
		$world = $this->world();
		$this->buildPlatform($world, -4, 4, -4, 4);

		foreach([
			BlockLegacyMetadata::RAIL_ASCENDING_EAST => [1, 0, 270],
			BlockLegacyMetadata::RAIL_ASCENDING_WEST => [-1, 0, 90],
			BlockLegacyMetadata::RAIL_ASCENDING_NORTH => [0, -1, 180],
			BlockLegacyMetadata::RAIL_ASCENDING_SOUTH => [0, 1, 0],
		] as $shape => [$dx, $dz, $yaw]){
			$this->buildPlatform($world, -4, 4, -4, 4);
			$flat = $dx === 0 ? BlockLegacyMetadata::RAIL_STRAIGHT_NORTH_SOUTH : BlockLegacyMetadata::RAIL_STRAIGHT_EAST_WEST;

			for($i = -2; $i <= 4; ++$i){
				$rx = $i * $dx;
				$rz = $i * $dz;
				$ry = 64 + max(0, min(2, $i));
				if($ry > 64){
					$world->setBlockAt($rx, $ry - 1, $rz, VanillaBlocks::STONE(), false);
				}
				$world->setBlockAt($rx, $ry, $rz, ($i === 0 || $i === 1)
					? VanillaBlocks::POWERED_RAIL()->setShape($shape)->setPowered(true)
					: VanillaBlocks::RAIL()->setShape($flat), false);
			}

			$cart = new Minecart(new Location(0.5 - $dx, 64.0625, 0.5 - $dz, $world, $yaw, 0.0));
			$cart->setMotion(new Vector3($dx * 0.15, 0.0, $dz * 0.15));
			$cart->spawnToAll();

			yield $this->waitUntil(
				fn() => (($cart->getLocation()->x - 0.5) * $dx + ($cart->getLocation()->z - 0.5) * $dz) > 1.6,
				60,
				"slope $shape climbs to upper rail"
			);
			$this->assertLessThan(0.05, abs($cart->getLocation()->y - 66.0625), "slope $shape reaches y=66.0625");
			$cart->close();

			// Block upper exit with stone and verify cart stops before it
			$world->setBlockAt($dx, 65, $dz, VanillaBlocks::STONE(), false);
			$blocked = new Minecart(new Location(0.5 - $dx, 64.0625, 0.5 - $dz, $world, $yaw, 0.0));
			$blocked->setMotion(new Vector3($dx * 0.2, 0.0, $dz * 0.2));
			$blocked->spawnToAll();

			yield $this->wait(25);
			$distance = ($blocked->getLocation()->x - 0.5) * $dx + ($blocked->getLocation()->z - 0.5) * $dz;
			$this->assertLessThan(0.2, $distance, "slope $shape stops before blocked exit");
			$blocked->close();
		}
	}

	public function testCurvedAndUTurnRails() : Generator{
		$world = $this->world();
		$ns = BlockLegacyMetadata::RAIL_STRAIGHT_NORTH_SOUTH;
		$ew = BlockLegacyMetadata::RAIL_STRAIGHT_EAST_WEST;
		$se = BlockLegacyMetadata::RAIL_CURVE_SOUTHEAST;
		$sw = BlockLegacyMetadata::RAIL_CURVE_SOUTHWEST;
		$nw = BlockLegacyMetadata::RAIL_CURVE_NORTHWEST;
		$ne = BlockLegacyMetadata::RAIL_CURVE_NORTHEAST;

		$routes = [
			"SE" => [[0, 1, $ns], [0, 0, $se], [1, 0, $ew]],
			"SW" => [[0, 1, $ns], [0, 0, $sw], [-1, 0, $ew]],
			"NW" => [[0, -1, $ns], [0, 0, $nw], [-1, 0, $ew]],
			"NE" => [[0, -1, $ns], [0, 0, $ne], [1, 0, $ew]],
			"U-turn north" => [[0, -1, $ns], [0, 0, $ne], [1, 0, $nw], [1, -1, $ns]],
			"U-turn south" => [[0, 1, $ns], [0, 0, $se], [1, 0, $sw], [1, 1, $ns]],
			"S-turn" => [[0, 1, $ns], [0, 0, $se], [1, 0, $nw], [1, -1, $ns]],
		];

		foreach($routes as $label => $route){
			$this->buildPlatform($world, -3, 3, -3, 3);
			foreach($route as [$x, $z, $shape]){
				$world->setBlockAt($x, 64, $z, VanillaBlocks::RAIL()->setShape($shape), false);
			}
			foreach([$route, array_reverse($route)] as $dirIdx => $path){
				[$sx, $sz] = $path[0];
				[$ex, $ez] = $path[count($path) - 1];
				$dirX = $path[1][0] - $sx;
				$dirZ = $path[1][1] - $sz;

				$cart = new Minecart(new Location($sx + 0.5, 64.0625, $sz + 0.5, $world, 0.0, 0.0));
				$cart->setMotion(new Vector3($dirX * 0.35, 0.0, $dirZ * 0.35));
				$cart->spawnToAll();

				yield $this->waitUntil(
					fn() => $cart->getLocation()->getFloorX() === $ex && $cart->getLocation()->getFloorZ() === $ez,
					40,
					"$label direction $dirIdx completes turn"
				);
				$cart->close();
			}
		}
	}

	public function testDetectorRailActivatesAndClearsWithMultipleCarts() : Generator{
		$world = $this->world();
		$this->buildPlatform($world, 0, 8, 0, 2);
		$detectorPos = new Vector3(3, 64, 1);
		$world->setBlock($detectorPos, VanillaBlocks::DETECTOR_RAIL()->setShape(BlockLegacyMetadata::RAIL_STRAIGHT_EAST_WEST));

		$cart1 = new Minecart(new Location(3.5, 64.0625, 1.5, $world, 0.0, 0.0));
		$cart1->spawnToAll();
		yield $this->waitUntil(function() use ($world, $detectorPos) : bool{
			$b = $world->getBlock($detectorPos);
			return $b instanceof DetectorRail && $b->isActivated();
		}, 20, "detector rail activates");

		$cart2 = new Minecart(new Location(3.5, 64.0625, 1.5, $world, 0.0, 0.0));
		$cart2->spawnToAll();
		yield $this->wait(2);

		$cart1->destroyMinecart(false);
		yield $this->wait(3);
		$midBlock = $world->getBlock($detectorPos);
		$this->assertTrue($midBlock instanceof DetectorRail && $midBlock->isActivated(), "detector stays active while second cart remains");

		$cart2->destroyMinecart(false);
		yield $this->wait(3);
		$endBlock = $world->getBlock($detectorPos);
		$this->assertTrue($endBlock instanceof DetectorRail && !$endBlock->isActivated(), "detector clears when last cart leaves");
	}
}
