<?php

declare(strict_types=1);

namespace Newlandpe\VanillaMinecarts\Tests;

use Generator;
use Golem\Attribute\FreshWorld;
use Golem\TestCase;
use Newlandpe\VanillaMinecarts\entity\Minecart;
use Newlandpe\VanillaMinecarts\MinecartRegistry;
use pocketmine\block\VanillaBlocks;
use pocketmine\data\bedrock\block\BlockLegacyMetadata;
use pocketmine\entity\Location;
use pocketmine\entity\Villager;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\protocol\InteractPacket;
use pocketmine\network\mcpe\protocol\SetActorLinkPacket;
use pocketmine\network\mcpe\protocol\types\entity\EntityLink;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataFlags;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataProperties;
use pocketmine\world\World;

#[FreshWorld]
final class RideableMinecartTest extends MinecartTestCase{

	private function buildTrack(World $world) : void{
		$this->prepareChunks($world, 0, 10, 0, 2, 63, 66);
		for($x = 0; $x <= 10; ++$x){
			$world->setBlockAt($x, 64, 1, VanillaBlocks::RAIL()->setShape(BlockLegacyMetadata::RAIL_STRAIGHT_EAST_WEST), false);
		}
	}

	public function testRegistryLifecycle() : void{
		$world = $this->world();
		$cartA = new Minecart(new Location(0.5, 64.0625, 0.5, $world, 0.0, 0.0));
		$cartB = new Minecart(new Location(1.5, 64.0625, 0.5, $world, 0.0, 0.0));

		MinecartRegistry::bind(42, $cartA);
		$this->assertSame($cartA, MinecartRegistry::getByRiderId(42));
		$this->assertTrue(MinecartRegistry::isRiding(42));

		MinecartRegistry::unbind(42, $cartB);
		$this->assertSame($cartA, MinecartRegistry::getByRiderId(42), "unbind ignores mismatched cart");

		MinecartRegistry::unbind(42, $cartA);
		$this->assertNull(MinecartRegistry::getByRiderId(42));
		$this->assertFalse(MinecartRegistry::isRiding(42));

		MinecartRegistry::bind(42, $cartA);
		$cartA->flagForDespawn();
		$this->assertNull(MinecartRegistry::getByRiderId(42), "flagged-for-despawn cart is purged");

		MinecartRegistry::bind(42, $cartB);
		MinecartRegistry::clear();
		$this->assertNull(MinecartRegistry::getByRiderId(42));

		$cartA->close();
		$cartB->close();
	}

	public function testPlayerMountAccelerateAndDismount() : Generator{
		$world = $this->world();
		$this->buildTrack($world);
		$steve = yield $this->spawnPlayer("Steve");

		$cart = new Minecart(new Location(2.5, 64.0625, 1.5, $world, 0.0, 0.0));
		$cart->spawnToAll();
		$steve->teleport(new Vector3(2.5, 64.0, 2.5));
		yield $this->wait(1);

		$steve->clearPackets();
		$this->assertTrue($steve->interactEntity($cart));
		$this->assertSame($steve->player(), $cart->getRider());
		$this->assertSame($cart, MinecartRegistry::getByRiderId($steve->player()->getId()));
		$riderMeta = $steve->player()->getNetworkProperties()->getAll();
		$riderFlags = isset($riderMeta[EntityMetadataProperties::FLAGS]) ? $riderMeta[EntityMetadataProperties::FLAGS]->getValue() : 0;
		$this->assertTrue(($riderFlags & (1 << EntityMetadataFlags::RIDING)) !== 0);
		$this->assertPacketSentTo($steve, SetActorLinkPacket::class, fn(SetActorLinkPacket $pk) : bool =>
			$pk->link->type === EntityLink::TYPE_RIDER && $pk->link->fromActorUniqueId === $cart->getId()
		);

		$startX = $cart->getLocation()->x;
		$cart->setRiderForwardInput(1.0);
		$steve->player()->setRotation(270.0, 0.0); // facing +X
		yield $this->wait(10);
		$this->assertGreaterThan($startX + 0.5, $cart->getLocation()->x, "rider forward input accelerates cart");

		$leavePk = new InteractPacket();
		$leavePk->action = InteractPacket::ACTION_LEAVE_VEHICLE;
		$leavePk->targetActorRuntimeId = $cart->getId();
		$leavePk->position = Vector3::zero();
		$steve->sendPacket($leavePk);
		yield $this->wait(1);

		$this->assertNull($cart->getRider());
		$this->assertFalse(MinecartRegistry::isRiding($steve->player()->getId()));
		$this->assertPacketSentTo($steve, SetActorLinkPacket::class, fn(SetActorLinkPacket $pk) : bool =>
			$pk->link->type === EntityLink::TYPE_REMOVE && $pk->link->fromActorUniqueId === $cart->getId()
		);
	}

	public function testActivatorRailEjectsAndQuitDismounts() : Generator{
		$world = $this->world();
		$this->buildTrack($world);
		$world->setBlockAt(4, 64, 1, VanillaBlocks::ACTIVATOR_RAIL()->setShape(BlockLegacyMetadata::RAIL_STRAIGHT_EAST_WEST)->setPowered(true));

		$steve = yield $this->spawnPlayer("Steve");
		$cart = new Minecart(new Location(4.5, 64.0625, 1.5, $world, 0.0, 0.0));
		$cart->spawnToAll();
		$this->assertTrue($cart->mount($steve->player()));

		yield $this->waitUntil(fn() => $cart->getRider() === null, 20, "powered activator rail ejects rider");

		$alex = yield $this->spawnPlayer("Alex");
		$cart2 = new Minecart(new Location(7.5, 64.0625, 1.5, $world, 0.0, 0.0));
		$cart2->spawnToAll();
		$this->assertTrue($cart2->mount($alex->player()));
		$alex->quit();
		yield $this->wait(1);
		$this->assertNull($cart2->getRider(), "disconnecting rider dismounts cleanly");
	}

	public function testEmptyMinecartPicksUpNearbyMob() : Generator{
		$world = $this->world();
		$this->buildTrack($world);

		$cart = new Minecart(new Location(5.5, 64.0625, 1.5, $world, 0.0, 0.0));
		$cart->spawnToAll();

		$mob = new Villager(new Location(5.5, 64.0625, 1.5, $world, 0.0, 0.0));
		$mob->spawnToAll();

		yield $this->waitUntil(fn() => $cart->getRider() === $mob, 20, "empty cart picks up nearby villager");
		$this->assertFalse($mob->hasGravity(), "mounted mob has gravity disabled");

		$cart->setMotion(new Vector3(0.2, 0.0, 0.0));
		yield $this->wait(5);
		$this->assertSame($mob, $cart->getRider());
		$this->assertLessThan(0.5, $mob->getPosition()->distance($cart->getPosition()));
	}
}
