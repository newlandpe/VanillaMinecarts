<?php

declare(strict_types=1);

namespace Newlandpe\VanillaMinecarts\Tests;

use Generator;
use Golem\Attribute\FreshWorld;
use Golem\TestCase;
use Newlandpe\VanillaMinecarts\entity\ChestMinecart;
use Newlandpe\VanillaMinecarts\entity\HopperMinecart;
use Newlandpe\VanillaMinecarts\inventory\MinecartInventory;
use Newlandpe\VanillaMinecarts\item\ChestMinecartItem;
use pocketmine\block\tile\Chest as ChestTile;
use pocketmine\block\tile\Furnace as FurnaceTile;
use pocketmine\block\tile\Hopper as HopperTile;
use pocketmine\block\VanillaBlocks;
use pocketmine\entity\EntityFactory;
use pocketmine\entity\Location;
use pocketmine\item\VanillaItems;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\protocol\ContainerOpenPacket;
use pocketmine\network\mcpe\protocol\types\inventory\WindowTypes;
use pocketmine\world\World;

#[FreshWorld]
final class ContainerMinecartTest extends MinecartTestCase{

	private function clearArea(World $world) : void{
		$this->prepareChunks($world, 0, 10, 0, 4, 62, 67);
	}

	public function testChestMinecartUiAndPersistence() : Generator{
		$world = $this->world();
		$this->clearArea($world);
		$world->setBlockAt(2, 63, 2, VanillaBlocks::STONE());
		$steve = yield $this->spawnPlayer("Steve");
		$steve->teleport(new Vector3(2.5, 64.0, 3.5));

		$cart = new ChestMinecart(new Location(2.5, 64.0, 2.5, $world, 0.0, 0.0));
		$cart->getInventory()->setItem(0, VanillaItems::DIAMOND()->setCount(5));
		$cart->spawnToAll();

		$steve->clearPackets();
		$this->assertTrue($steve->interactEntity($cart));
		$this->assertInstanceOf(MinecartInventory::class, $steve->player()->getCurrentWindow());
		$this->assertPacketSentTo($steve, ContainerOpenPacket::class, fn(ContainerOpenPacket $pk) : bool =>
			$pk->windowType === WindowTypes::CONTAINER && $pk->actorUniqueId === $cart->getId()
		);
		$steve->closeWindow();

		$nbt = $cart->saveNBT();
		$cart->close();
		$reloaded = EntityFactory::getInstance()->createFromData($world, $nbt);
		$this->assertInstanceOf(ChestMinecart::class, $reloaded);
		$this->assertTrue($reloaded->getInventory()->getItem(0)->equalsExact(VanillaItems::DIAMOND()->setCount(5)));

		$reloaded->spawnToAll();
		$reloaded->destroyMinecart(true);
		yield $this->wait(1);
		$foundCartItem = false;
		$foundDiamond = false;
		foreach($world->getEntities() as $entity){
			if($entity instanceof \pocketmine\entity\object\ItemEntity){
				if($entity->getItem()->equals(ChestMinecartItem::create(), false, false)){
					$foundCartItem = true;
				}
				if($entity->getItem()->equals(VanillaItems::DIAMOND(), false, false)){
					$foundDiamond = true;
				}
			}
		}
		$this->assertTrue($foundCartItem && $foundDiamond, "destroying chest minecart drops cart and contents");
	}

	public function testChestMinecartHopperTransfer() : Generator{
		$world = $this->world();
		$this->clearArea($world);
		$world->setBlockAt(4, 63, 2, VanillaBlocks::HOPPER()->setFacing(Facing::DOWN));
		$world->setBlockAt(4, 65, 2, VanillaBlocks::HOPPER()->setFacing(Facing::DOWN));

		$topTile = $world->getTileAt(4, 65, 2);
		$bottomTile = $world->getTileAt(4, 63, 2);
		$this->assertInstanceOf(HopperTile::class, $topTile);
		$this->assertInstanceOf(HopperTile::class, $bottomTile);
		$topTile->getInventory()->setItem(0, VanillaItems::IRON_INGOT()->setCount(2));

		$cart = new ChestMinecart(new Location(4.5, 64.0, 2.5, $world, 0.0, 0.0));
		$cart->getInventory()->setItem(0, VanillaItems::GOLD_INGOT()->setCount(1));
		$cart->spawnToAll();

		yield $this->waitUntil(
			fn() => $bottomTile->getInventory()->contains(VanillaItems::GOLD_INGOT()) && $cart->getInventory()->contains(VanillaItems::IRON_INGOT()),
			40,
			"hoppers pull from and push into chest minecart"
		);
	}

	public function testHopperMinecartUiSuctionAndActivatorToggle() : Generator{
		$world = $this->world();
		$this->clearArea($world);
		$world->setBlockAt(2, 63, 2, VanillaBlocks::STONE());
		$steve = yield $this->spawnPlayer("Steve");
		$steve->teleport(new Vector3(2.5, 64.0, 3.5));

		$cart = new HopperMinecart(new Location(2.5, 64.0, 2.5, $world, 0.0, 0.0));
		$cart->spawnToAll();
		$this->assertSame(5, $cart->getInventory()->getSize());
		$this->assertSame(WindowTypes::HOPPER, $cart->getInventory()->getWindowType());
		$this->assertTrue($cart->isEnabled());

		$steve->clearPackets();
		$this->assertTrue($steve->interactEntity($cart));
		$this->assertInstanceOf(MinecartInventory::class, $steve->player()->getCurrentWindow());
		$this->assertPacketSentTo($steve, ContainerOpenPacket::class, fn(ContainerOpenPacket $pk) : bool =>
			$pk->windowType === WindowTypes::HOPPER && $pk->actorUniqueId === $cart->getId()
		);
		$steve->closeWindow();

		// Suck nearby dropped item (high pickupDelay so Steve does not collect it first)
		$world->dropItem(new Vector3(2.5, 64.5, 2.5), VanillaItems::COAL()->setCount(3), Vector3::zero(), 40);
		yield $this->waitUntil(
			fn() => $cart->getInventory()->contains(VanillaItems::COAL()->setCount(3)),
			20,
			"hopper minecart sucks dropped items"
		);

		// Pull from chest above & push to hopper below
		$world->setBlockAt(6, 63, 2, VanillaBlocks::HOPPER()->setFacing(Facing::DOWN));
		$world->setBlockAt(6, 65, 2, VanillaBlocks::CHEST());
		$chestTile = $world->getTileAt(6, 65, 2);
		$hopperBelow = $world->getTileAt(6, 63, 2);
		$this->assertInstanceOf(ChestTile::class, $chestTile);
		$this->assertInstanceOf(HopperTile::class, $hopperBelow);
		$chestTile->getInventory()->setItem(0, VanillaItems::EMERALD()->setCount(1));

		$pullCart = new HopperMinecart(new Location(6.5, 64.0, 2.5, $world, 0.0, 0.0));
		$pullCart->spawnToAll();
		yield $this->waitUntil(
			fn() => $hopperBelow->getInventory()->contains(VanillaItems::EMERALD()),
			40,
			"hopper minecart pulls from chest above and outputs below"
		);
		$pullCart->close();

		// Pull furnace result above
		$world->setBlockAt(8, 63, 2, VanillaBlocks::STONE());
		$world->setBlockAt(8, 65, 2, VanillaBlocks::FURNACE());
		$furnaceTile = $world->getTileAt(8, 65, 2);
		$this->assertInstanceOf(FurnaceTile::class, $furnaceTile);
		$furnaceTile->getInventory()->setResult(VanillaItems::STEAK()->setCount(1));

		$furnaceCart = new HopperMinecart(new Location(8.5, 64.0, 2.5, $world, 0.0, 0.0));
		$furnaceCart->spawnToAll();
		yield $this->waitUntil(
			fn() => $furnaceCart->getInventory()->contains(VanillaItems::STEAK()),
			20,
			"hopper minecart pulls furnace result"
		);
		$furnaceCart->close();

		// Activator rail toggles Enabled and persists in NBT
		$world->setBlockAt(2, 64, 2, VanillaBlocks::ACTIVATOR_RAIL()->setPowered(true));
		yield $this->waitUntil(fn() => !$cart->isEnabled(), 20, "powered activator rail disables hopper minecart");
		$disabledNbt = $cart->saveNBT();
		$this->assertSame(0, $disabledNbt->getByte("Enabled"));
		$world->setBlockAt(2, 64, 2, VanillaBlocks::ACTIVATOR_RAIL()->setPowered(false));
		yield $this->waitUntil(fn() => $cart->isEnabled(), 20, "unpowered activator rail re-enables hopper minecart");

		$reloaded = EntityFactory::getInstance()->createFromData($world, $disabledNbt->setTag("Pos", $cart->saveNBT()->getListTag("Pos")));
		$this->assertInstanceOf(HopperMinecart::class, $reloaded);
		$this->assertFalse($reloaded->isEnabled());
		$reloaded->close();
	}
}
