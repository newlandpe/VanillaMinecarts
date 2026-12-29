<?php

declare(strict_types=1);

namespace Newlandpe\VanillaMinecarts\Tests;

use Generator;
use Golem\Attribute\FreshWorld;
use Newlandpe\VanillaMinecarts\entity\TntMinecart;
use pocketmine\block\VanillaBlocks;
use pocketmine\data\bedrock\block\BlockLegacyMetadata;
use pocketmine\entity\Entity;
use pocketmine\entity\EntityFactory;
use pocketmine\entity\Location;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\event\entity\EntityPreExplodeEvent;
use pocketmine\event\EventPriority;
use pocketmine\event\HandlerListManager;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataFlags;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataProperties;
use pocketmine\world\World;
use ReflectionMethod;

#[FreshWorld]
final class TntMinecartTest extends MinecartTestCase{

	private function buildFloor(World $world) : void{
		$this->prepareChunks($world, 0, 10, 0, 4, 63, 72);
	}

	/** @return array<int, \pocketmine\network\mcpe\protocol\types\entity\MetadataProperty> */
	private function allMeta(Entity $entity) : array{
		return (new ReflectionMethod(Entity::class, "getAllNetworkData"))->invoke($entity);
	}

	public function testPrimingMetadataAndNbtReload() : void{
		$world = $this->world();
		$this->buildFloor($world);

		$cart = new TntMinecart(new Location(2.5, 64.0, 2.5, $world, 0.0, 0.0));
		$this->assertFalse($cart->isPrimed());
		$this->assertSame(-1, $cart->getFuse());
		$meta = $this->allMeta($cart);
		$flags = isset($meta[EntityMetadataProperties::FLAGS]) ? $meta[EntityMetadataProperties::FLAGS]->getValue() : 0;
		$this->assertTrue(($flags & (1 << EntityMetadataFlags::IGNITED)) === 0);
		$this->assertSame(-1, $meta[EntityMetadataProperties::FUSE_LENGTH]->getValue());

		$cart->prime();
		$this->assertTrue($cart->isPrimed());
		$this->assertSame(TntMinecart::DEFAULT_FUSE, $cart->getFuse());
		$cart->prime(20);
		$this->assertSame(TntMinecart::DEFAULT_FUSE, $cart->getFuse(), "prime() is idempotent");

		$nbt = $cart->saveNBT();
		$nbt->setInt("TNTFuse", 35);
		$cart->close();

		$reloaded = EntityFactory::getInstance()->createFromData($world, $nbt);
		$this->assertInstanceOf(TntMinecart::class, $reloaded);
		$this->assertTrue($reloaded->isPrimed());
		$this->assertSame(35, $reloaded->getFuse());
		$reloadedMeta = $this->allMeta($reloaded);
		$reloadedFlags = isset($reloadedMeta[EntityMetadataProperties::FLAGS]) ? $reloadedMeta[EntityMetadataProperties::FLAGS]->getValue() : 0;
		$this->assertTrue(($reloadedFlags & (1 << EntityMetadataFlags::IGNITED)) !== 0);
		$this->assertSame(35, $reloadedMeta[EntityMetadataProperties::FUSE_LENGTH]->getValue());
		$reloaded->close();

		$zeroFuse = new TntMinecart(new Location(4.5, 64.0, 2.5, $world, 0.0, 0.0));
		$zeroFuse->prime(0);
		$zeroMeta = $this->allMeta($zeroFuse);
		$this->assertTrue($zeroFuse->isPrimed());
		$this->assertSame(0, $zeroMeta[EntityMetadataProperties::FUSE_LENGTH]->getValue());
		$zeroFuse->close();
	}

	public function testActivatorRailPrimesAndExplodes() : Generator{
		$world = $this->world();
		$this->buildFloor($world);
		$world->setBlockAt(4, 64, 2, VanillaBlocks::ACTIVATOR_RAIL()->setShape(BlockLegacyMetadata::RAIL_STRAIGHT_EAST_WEST)->setPowered(true));

		$exploded = false;
		$listener = $this->server()->getPluginManager()->registerEvent(
			EntityPreExplodeEvent::class,
			static function(EntityPreExplodeEvent $event) use (&$exploded) : void{
				if($event->getEntity() instanceof TntMinecart){
					$exploded = true;
					$event->setBlockBreaking(false);
				}
			},
			EventPriority::NORMAL,
			$this->plugin()
		);

		try{
			$cart = new TntMinecart(new Location(4.5, 64.0625, 2.5, $world, 0.0, 0.0));
			$cart->spawnToAll();

			yield $this->waitUntil(fn() => $cart->isPrimed(), 10, "activator rail primes TNT minecart");
			yield $this->waitUntil(function() use (&$exploded) : bool{ return $exploded; }, 100, "primed TNT minecart explodes after fuse");
			$this->assertTrue($cart->isFlaggedForDespawn() || $cart->isClosed());
		}finally{
			HandlerListManager::global()->unregisterAll($listener);
		}
	}

	public function testFireDamageAndHighFallDetonateImmediately() : Generator{
		$world = $this->world();
		$this->buildFloor($world);

		$explodedIds = [];
		$listener = $this->server()->getPluginManager()->registerEvent(
			EntityPreExplodeEvent::class,
			static function(EntityPreExplodeEvent $event) use (&$explodedIds) : void{
				if($event->getEntity() instanceof TntMinecart){
					$explodedIds[] = $event->getEntity()->getId();
					$event->setBlockBreaking(false);
				}
			},
			EventPriority::NORMAL,
			$this->plugin()
		);

		try{
			$fireCart = new TntMinecart(new Location(2.5, 64.0, 2.5, $world, 0.0, 0.0));
			$fireCart->spawnToAll();
			$fireCart->attack(new EntityDamageEvent($fireCart, EntityDamageEvent::CAUSE_FIRE, 1.0));
			$this->assertContains($fireCart->getId(), $explodedIds, "fire damage detonates TNT minecart immediately");

			$fallCart = new TntMinecart(new Location(6.5, 69.0, 2.5, $world, 0.0, 0.0));
			$fallCart->spawnToAll();
			yield $this->waitUntil(
				function() use (&$explodedIds, $fallCart) : bool{ return in_array($fallCart->getId(), $explodedIds, true); },
				60,
				"fall >= 3 blocks detonates TNT minecart"
			);
		}finally{
			HandlerListManager::global()->unregisterAll($listener);
		}
	}
}