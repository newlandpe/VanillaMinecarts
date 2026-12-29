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

use Newlandpe\VanillaMinecarts\item\TntMinecartItem;
use pocketmine\entity\Explosive;
use pocketmine\event\entity\EntityDamageByChildEntityEvent;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\event\entity\EntityPreExplodeEvent;
use pocketmine\item\Item;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\network\mcpe\protocol\types\entity\EntityIds;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataCollection;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataFlags;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataProperties;
use pocketmine\world\Explosion;
use pocketmine\world\Position;
use pocketmine\world\sound\IgniteSound;
use function max;
use function min;
use function mt_rand;
use function sqrt;

/**
 * Vanilla TNT minecart with persistent fuse countdown, activator rail priming,
 * fire/explosion/fall detonation, and speed-scaled explosion radius.
 */
final class TntMinecart extends AbstractMinecart implements Explosive{

	private const TAG_FUSE = "TNTFuse";
	public const DEFAULT_FUSE = 80;

	private int $fuse = -1;

	public static function getNetworkTypeId() : string{
		return EntityIds::TNT_MINECART;
	}

	public function getPickedItem() : ?Item{
		return TntMinecartItem::create();
	}

	public function getFuse() : int{
		return $this->fuse;
	}

	public function isPrimed() : bool{
		return $this->fuse >= 0;
	}

	public function prime(int $fuse = self::DEFAULT_FUSE) : void{
		if($this->fuse >= 0){
			return;
		}
		$this->fuse = max(0, $fuse);
		$this->networkPropertiesDirty = true;
		if(!$this->isClosed()){
			$this->scheduleUpdate();
			if($this->location->isValid()){
				$this->broadcastSound(new IgniteSound());
			}
		}
	}

	protected function initEntity(CompoundTag $nbt) : void{
		parent::initEntity($nbt);
		$this->fuse = $nbt->getInt(self::TAG_FUSE, -1);
	}

	public function saveNBT() : CompoundTag{
		$nbt = parent::saveNBT();
		$nbt->setInt(self::TAG_FUSE, $this->fuse);
		return $nbt;
	}

	protected function syncNetworkData(EntityMetadataCollection $properties) : void{
		parent::syncNetworkData($properties);
		$properties->setGenericFlag(EntityMetadataFlags::IGNITED, $this->fuse >= 0);
		// Preserve -1 for inactive TNT. Zero is the end of an active countdown.
		$properties->setInt(EntityMetadataProperties::FUSE_LENGTH, $this->fuse);
	}

	protected function getRailDrag() : float{
		return 0.96;
	}

	protected function onPoweredActivatorRail() : void{
		$this->prime();
	}

	protected function onHitGround() : ?float{
		if($this->fallDistance >= 3.0){
			$this->explode();
		}
		return parent::onHitGround();
	}

	public function attack(EntityDamageEvent $source) : void{
		if($this->isClosed() || $this->isFlaggedForDespawn()){
			return;
		}
		$cause = $source->getCause();
		$detonate = $cause === EntityDamageEvent::CAUSE_FIRE
			|| $cause === EntityDamageEvent::CAUSE_FIRE_TICK
			|| $cause === EntityDamageEvent::CAUSE_LAVA
			|| $cause === EntityDamageEvent::CAUSE_BLOCK_EXPLOSION
			|| $cause === EntityDamageEvent::CAUSE_ENTITY_EXPLOSION
			|| ($source instanceof EntityDamageByChildEntityEvent && $source->getChild()->isOnFire());

		if($detonate){
			$source->call();
			if(!$source->isCancelled()){
				$this->explode();
			}
			return;
		}
		parent::attack($source);
	}

	protected function onMinecartTick(int $tickDiff) : bool{
		if($this->fuse >= 0){
			$this->fuse -= $tickDiff;
			$this->networkPropertiesDirty = true;
			if($this->fuse <= 0){
				$this->explode();
				return false;
			}
			return true;
		}
		if($this->isOnFire()){
			$this->prime();
			return true;
		}
		return false;
	}

	public function explode() : void{
		if($this->isClosed() || $this->isFlaggedForDespawn()){
			return;
		}
		$this->clearDetectorRail();
		$this->flagForDespawn();

		$speedSq = min(5.0, $this->motion->x * $this->motion->x + $this->motion->z * $this->motion->z);
		$radius = 4.0 + (mt_rand(0, 1000) / 1000.0) * 1.5 * sqrt($speedSq);

		$ev = new EntityPreExplodeEvent($this, $radius);
		$ev->call();
		if(!$ev->isCancelled()){
			$explosion = new Explosion(
				Position::fromObject($this->location->add(0.0, $this->size->getHeight() / 2.0, 0.0), $this->getWorld()),
				$ev->getRadius(),
				$this,
				$ev->getFireChance()
			);
			if($ev->isBlockBreaking()){
				$explosion->explodeA();
			}
			$explosion->explodeB();
		}
	}

	protected function onDestroyMinecart(bool $dropCartItem) : void{
		if($dropCartItem){
			$this->getWorld()->dropItem($this->location, TntMinecartItem::create());
		}
	}
}
