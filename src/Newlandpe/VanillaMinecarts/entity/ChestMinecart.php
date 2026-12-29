<?php

/*
 *
 * __     __          _ _ _       __  __ _                           _
 * \ \   / /_ _ _ __ (_) | | __ _|  \/  (_)_ __   ___  ___ __ _ _ __| |_ ___
 *  \ \ / / _` | '_ \| | | |/ _` | |\/| | | '_ \ / _ \/ __/ _` | '__| __/ __|
 *   \ V / (_| | | | | | | | (_| | |  | | | | | |  __/ (_| (_| | |  | |_\__ \
 *    \_/ \__,_|_| |_|_|_|_|\__,_|_|  |_|_|_| |_|\___|\___\__,_|_|   \__|___/
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the CSSM Unlimited License v2.0.
 *
 * This license permits unlimited use, modification, and distribution
 * for any purpose while maintaining authorship attribution.
 *
 * The software is provided "as is" without warranty of any kind.
 *
 * @author Serhii Cherneha
 * @link https://chernega.eu.org/
 *
 *
 */

declare(strict_types=1);

namespace Newlandpe\VanillaMinecarts\entity;

use Newlandpe\VanillaMinecarts\inventory\MinecartInventory;
use Newlandpe\VanillaMinecarts\item\ChestMinecartItem;
use pocketmine\block\Hopper as HopperBlock;
use pocketmine\block\tile\Hopper as HopperTile;
use pocketmine\inventory\Inventory;
use pocketmine\inventory\InventoryHolder;
use pocketmine\item\Item;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\nbt\NBT;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\ListTag;
use pocketmine\network\mcpe\protocol\types\entity\EntityIds;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataCollection;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataProperties;
use pocketmine\network\mcpe\protocol\types\inventory\WindowTypes;
use pocketmine\player\Player;
use function count;
use function max;

/**
 * Vanilla chest minecart with 27-slot persistent inventory, native entity UI,
 * and automatic hopper pulling/pushing.
 */
final class ChestMinecart extends AbstractMinecart implements InventoryHolder{

	private MinecartInventory $inventory;
	private int $hopperCooldown = 0;

	public static function getNetworkTypeId() : string{
		return EntityIds::CHEST_MINECART;
	}

	public function getPickedItem() : ?Item{
		return ChestMinecartItem::create();
	}

	protected function initEntity(CompoundTag $nbt) : void{
		parent::initEntity($nbt);
		$this->inventory = new MinecartInventory($this);

		$itemsTag = $nbt->getListTag("Items");
		if($itemsTag !== null){
			foreach($itemsTag as $itemTag){
				if(!$itemTag instanceof CompoundTag){
					continue;
				}
				$slot = $itemTag->getByte("Slot", -1);
				if($slot < 0 || $slot >= 27){
					continue;
				}
				try{
					$this->inventory->setItem($slot, Item::nbtDeserialize($itemTag));
				}catch(\Exception){
					// Ignore items that this server version cannot deserialize
				}
			}
		}
	}

	public function saveNBT() : CompoundTag{
		$nbt = parent::saveNBT();
		$items = [];
		foreach($this->inventory->getContents() as $slot => $item){
			$items[] = $item->nbtSerialize($slot);
		}
		$nbt->setTag("Items", new ListTag($items, NBT::TAG_Compound));
		return $nbt;
	}

	protected function syncNetworkData(EntityMetadataCollection $properties) : void{
		parent::syncNetworkData($properties);
		$properties->setString(EntityMetadataProperties::INTERACTIVE_TAG, "action.interact.opencontainer");
		$properties->setByte(EntityMetadataProperties::CONTAINER_TYPE, WindowTypes::CONTAINER);
		$properties->setInt(EntityMetadataProperties::CONTAINER_BASE_SIZE, 27);
	}

	public function getInventory() : MinecartInventory{
		return $this->inventory;
	}

	public function onInteract(Player $player, Vector3 $clickPos) : bool{
		$player->setCurrentWindow($this->inventory);
		return true;
	}

	protected function getRailDrag() : float{
		return max(0.96, 0.997 - count($this->inventory->getContents()) * 0.001);
	}

	protected function onMinecartTick(int $tickDiff) : bool{
		$this->hopperCooldown -= $tickDiff;
		if($this->hopperCooldown > 0){
			return $this->hasAdjacentHopper();
		}

		$foundHopper = false;
		$transferred = false;
		$world = $this->getWorld();
		$pos = $this->location->floor();

		// Pull 1 item from minecart into an unpowered hopper below
		$belowPos = $pos->down();
		$belowBlock = $world->getBlock($belowPos);
		if($belowBlock instanceof HopperBlock){
			$foundHopper = true;
			if(!$belowBlock->isPowered()){
				$tile = $world->getTile($belowPos);
				if($tile instanceof HopperTile && $this->transferOneItem($this->inventory, $tile->getInventory())){
					$transferred = true;
				}
			}
		}

		// Push 1 item from hoppers above or horizontally pointing into this cart
		if(!$transferred){
			$inputChecks = [
				[$pos->up(), Facing::DOWN],
				[$pos->north(), Facing::SOUTH],
				[$pos->south(), Facing::NORTH],
				[$pos->west(), Facing::EAST],
				[$pos->east(), Facing::WEST],
			];
			foreach($inputChecks as [$neighborPos, $expectedFacing]){
				$neighborBlock = $world->getBlock($neighborPos);
				if($neighborBlock instanceof HopperBlock && $neighborBlock->getFacing() === $expectedFacing){
					$foundHopper = true;
					if(!$neighborBlock->isPowered()){
						$tile = $world->getTile($neighborPos);
						if($tile instanceof HopperTile && $this->transferOneItem($tile->getInventory(), $this->inventory)){
							$transferred = true;
							break;
						}
					}
				}
			}
		}

		$this->hopperCooldown = $transferred ? 8 : ($foundHopper ? 4 : 8);
		return $foundHopper;
	}

	protected function onDestroyMinecart(bool $dropCartItem) : void{
		foreach($this->inventory->getViewers() as $viewer){
			$viewer->removeCurrentWindow();
		}
		$world = $this->getWorld();
		foreach($this->inventory->getContents() as $item){
			$world->dropItem($this->location, $item);
		}
		$this->inventory->clearAll();
		if($dropCartItem){
			$world->dropItem($this->location, ChestMinecartItem::create());
		}
	}

	private function hasAdjacentHopper() : bool{
		$world = $this->getWorld();
		$pos = $this->location->floor();
		if($world->getBlock($pos->down()) instanceof HopperBlock){
			return true;
		}
		$checks = [
			[$pos->up(), Facing::DOWN],
			[$pos->north(), Facing::SOUTH],
			[$pos->south(), Facing::NORTH],
			[$pos->west(), Facing::EAST],
			[$pos->east(), Facing::WEST],
		];
		foreach($checks as [$neighborPos, $expectedFacing]){
			$block = $world->getBlock($neighborPos);
			if($block instanceof HopperBlock && $block->getFacing() === $expectedFacing){
				return true;
			}
		}
		return false;
	}

	private function transferOneItem(Inventory $from, Inventory $to) : bool{
		foreach($from->getContents() as $slot => $item){
			if($item->isNull()){
				continue;
			}
			$single = (clone $item)->setCount(1);
			if($to->canAddItem($single)){
				$to->addItem($single);
				$remaining = clone $item;
				$remaining->pop();
				$from->setItem($slot, $remaining);
				return true;
			}
		}
		return false;
	}
}
