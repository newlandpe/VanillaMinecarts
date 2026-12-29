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
use Newlandpe\VanillaMinecarts\item\HopperMinecartItem;
use pocketmine\block\Hopper as HopperBlock;
use pocketmine\block\tile\Container;
use pocketmine\block\tile\Furnace;
use pocketmine\block\tile\Hopper as HopperTile;
use pocketmine\entity\object\ItemEntity;
use pocketmine\inventory\Inventory;
use pocketmine\inventory\InventoryHolder;
use pocketmine\item\Item;
use pocketmine\math\AxisAlignedBB;
use pocketmine\math\Vector3;
use pocketmine\nbt\NBT;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\nbt\tag\ListTag;
use pocketmine\network\mcpe\protocol\types\entity\EntityIds;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataCollection;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataProperties;
use pocketmine\network\mcpe\protocol\types\inventory\WindowTypes;
use pocketmine\player\Player;

/**
 * Vanilla hopper minecart with 5-slot persistent inventory, item suction,
 * container pulling from above, hopper output below, and activator rail toggling.
 */
final class HopperMinecart extends AbstractMinecart implements InventoryHolder{

	private const TAG_ENABLED = "Enabled";

	private MinecartInventory $inventory;
	private bool $enabled = true;
	private int $pullCooldown = 0;
	private int $hopperOutCooldown = 0;

	public static function getNetworkTypeId() : string{
		return EntityIds::HOPPER_MINECART;
	}

	public function getPickedItem() : ?Item{
		return HopperMinecartItem::create();
	}

	public function isEnabled() : bool{
		return $this->enabled;
	}

	public function setEnabled(bool $enabled) : void{
		$this->enabled = $enabled;
		if($enabled && !$this->isClosed()){
			$this->scheduleUpdate();
		}
	}

	protected function initEntity(CompoundTag $nbt) : void{
		parent::initEntity($nbt);
		$this->inventory = new MinecartInventory($this, 5, WindowTypes::MINECART_HOPPER);
		$this->enabled = $nbt->getByte(self::TAG_ENABLED, 1) !== 0;

		$itemsTag = $nbt->getListTag("Items");
		if($itemsTag !== null){
			foreach($itemsTag as $itemTag){
				if(!$itemTag instanceof CompoundTag){
					continue;
				}
				$slot = $itemTag->getByte("Slot", -1);
				if($slot < 0 || $slot >= 5){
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
		$nbt->setByte(self::TAG_ENABLED, $this->enabled ? 1 : 0);
		return $nbt;
	}

	protected function syncNetworkData(EntityMetadataCollection $properties) : void{
		parent::syncNetworkData($properties);
		$properties->setString(EntityMetadataProperties::INTERACTIVE_TAG, "action.interact.opencontainer");
		$properties->setByte(EntityMetadataProperties::CONTAINER_TYPE, WindowTypes::MINECART_HOPPER);
		$properties->setInt(EntityMetadataProperties::CONTAINER_BASE_SIZE, 5);
	}

	public function getInventory() : MinecartInventory{
		return $this->inventory;
	}

	public function onInteract(Player $player, Vector3 $clickPos) : bool{
		$player->setCurrentWindow($this->inventory);
		return true;
	}

	protected function onActivatorRail(bool $powered) : void{
		$this->setEnabled(!$powered);
	}

	protected function getRailDrag() : float{
		return 0.98;
	}

	protected function onMinecartTick(int $tickDiff) : bool{
		$world = $this->getWorld();
		$pos = $this->location->floor();

		if($this->enabled){
			$this->pullCooldown -= $tickDiff;
			if($this->pullCooldown <= 0){
				$pulled = $this->pullFromContainerAbove($pos->up());
				if(!$pulled){
					$this->suckItems();
				}
				$this->pullCooldown = 1;
			}
		}

		$belowPos = $pos->down();
		$belowBlock = $world->getBlock($belowPos);
		$hasHopperBelow = $belowBlock instanceof HopperBlock;
		$this->hopperOutCooldown -= $tickDiff;
		if($hasHopperBelow && $this->hopperOutCooldown <= 0){
			if(!$belowBlock->isPowered()){
				$tile = $world->getTile($belowPos);
				if($tile instanceof HopperTile){
					$this->transferOneItem($this->inventory, $tile->getInventory());
				}
			}
			$this->hopperOutCooldown = 8;
		}

		return $this->enabled || $hasHopperBelow;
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
			$world->dropItem($this->location, HopperMinecartItem::create());
		}
	}

	private function pullFromContainerAbove(Vector3 $abovePos) : bool{
		$tile = $this->getWorld()->getTile($abovePos);
		if($tile instanceof Furnace){
			$furnaceInv = $tile->getInventory();
			$result = $furnaceInv->getResult();
			if(!$result->isNull()){
				$single = (clone $result)->setCount(1);
				if($this->inventory->canAddItem($single)){
					$this->inventory->addItem($single);
					$remaining = clone $result;
					$remaining->pop();
					$furnaceInv->setResult($remaining);
					return true;
				}
			}
			return false;
		}
		if($tile instanceof Container){
			return $this->transferOneItem($tile->getInventory(), $this->inventory);
		}
		return false;
	}

	private function suckItems() : void{
		$suckBB = new AxisAlignedBB(
			$this->location->x - 0.75,
			$this->location->y,
			$this->location->z - 0.75,
			$this->location->x + 0.75,
			$this->location->y + 2.0,
			$this->location->z + 0.75
		);
		foreach($this->getWorld()->getNearbyEntities($suckBB, $this) as $entity){
			if(!$entity instanceof ItemEntity || !$entity->isAlive() || $entity->isFlaggedForDespawn()){
				continue;
			}
			$item = $entity->getItem();
			if($item->isNull()){
				continue;
			}
			$addable = $this->inventory->getAddableItemQuantity($item);
			if($addable <= 0){
				continue;
			}
			$take = (clone $item)->setCount($addable);
			$this->inventory->addItem($take);
			if($addable >= $item->getCount()){
				$entity->flagForDespawn();
			}else{
				$entity->setStackSize($item->getCount() - $addable);
			}
		}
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
