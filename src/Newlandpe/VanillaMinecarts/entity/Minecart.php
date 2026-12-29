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

use Newlandpe\VanillaMinecarts\MinecartRegistry;
use pocketmine\block\BaseRail;
use pocketmine\entity\Attribute;
use pocketmine\entity\Entity;
use pocketmine\entity\Living;
use pocketmine\item\Item;
use pocketmine\item\VanillaItems;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\NetworkBroadcastUtils;
use pocketmine\network\mcpe\protocol\AddActorPacket;
use pocketmine\network\mcpe\protocol\SetActorLinkPacket;
use pocketmine\network\mcpe\protocol\types\entity\Attribute as NetworkAttribute;
use pocketmine\network\mcpe\protocol\types\entity\EntityIds;
use pocketmine\network\mcpe\protocol\types\entity\EntityLink;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataCollection;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataFlags;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataProperties;
use pocketmine\network\mcpe\protocol\types\entity\PropertySyncData;
use pocketmine\player\Player;
use function array_map;
use function array_values;
use function cos;
use function deg2rad;
use function sin;

/**
 * Rideable vanilla minecart supporting players (W acceleration, Shift dismount),
 * automatic mob pickup on collision, powered activator rail ejection, and multiplayer link sync.
 */
final class Minecart extends AbstractMinecart{

	private ?Living $rider = null;
	private float $riderForwardInput = 0.0;
	private bool $riderHadGravity = true;
	private int $dismountCooldown = 0;

	public static function getNetworkTypeId() : string{
		return EntityIds::MINECART;
	}

	public function getPickedItem() : ?Item{
		return VanillaItems::MINECART();
	}

	public function getRider() : ?Living{
		return $this->rider;
	}

	protected function syncNetworkData(EntityMetadataCollection $properties) : void{
		parent::syncNetworkData($properties);
		$properties->setString(EntityMetadataProperties::INTERACTIVE_TAG, $this->rider === null ? "action.interact.ride.minecart" : "");
		$properties->setByte(EntityMetadataProperties::CONTROLLING_RIDER_SEAT_NUMBER, 0);
	}

	public function setRiderForwardInput(float $input) : void{
		$this->riderForwardInput = $input;
		if($input > 0.01){
			$this->setForceMovementUpdate();
			$this->scheduleUpdate();
		}
	}

	public function mount(Living $entity) : bool{
		if($this->rider !== null || !$entity->isAlive() || $entity->isClosed() || $entity->isFlaggedForDespawn()){
			return false;
		}
		if($entity instanceof Player && $entity->isSpectator()){
			return false;
		}

		$existing = MinecartRegistry::getByRiderId($entity->getId());
		if($existing !== null && $existing !== $this){
			$existing->dismountRider();
		}

		$this->rider = $entity;
		$this->riderForwardInput = 0.0;
		MinecartRegistry::bind($entity->getId(), $this);

		$props = $entity->getNetworkProperties();
		$props->setVector3(
			EntityMetadataProperties::RIDER_SEAT_POSITION,
			$entity instanceof Player ? new Vector3(0.0, 1.0, 0.0) : new Vector3(0.0, 0.35, 0.0)
		);
		$props->setGenericFlag(EntityMetadataFlags::RIDING, true);
		$props->setGenericFlag(EntityMetadataFlags::SADDLED, true);
		if($entity instanceof Player){
			$props->setGenericFlag(EntityMetadataFlags::WASD_CONTROLLED, true);
		}
		$props->setByte(EntityMetadataProperties::RIDER_ROTATION_LOCKED, 0);
		$entity->sendData(null, $props->getDirty());
		$props->clearDirtyProperties();

		if(!$entity instanceof Player){
			$this->riderHadGravity = $entity->hasGravity();
			$entity->setHasGravity(false);
			$entity->setMotion(Vector3::zero());
		}

		$this->networkPropertiesDirty = true;
		$this->broadcastLink(EntityLink::TYPE_RIDER, $entity);
		$this->setForceMovementUpdate();
		$this->scheduleUpdate();
		return true;
	}

	public function dismountRider(bool $fromActivatorRail = false) : void{
		$rider = $this->rider;
		if($rider === null){
			return;
		}

		$this->rider = null;
		$this->riderForwardInput = 0.0;
		$this->dismountCooldown = $fromActivatorRail ? 40 : 20;
		MinecartRegistry::unbind($rider->getId(), $this);
		$this->networkPropertiesDirty = true;

		if(!$rider->isClosed()){
			$props = $rider->getNetworkProperties();
			$props->setGenericFlag(EntityMetadataFlags::RIDING, false);
			$props->setGenericFlag(EntityMetadataFlags::SADDLED, false);
			if($rider instanceof Player){
				$props->setGenericFlag(EntityMetadataFlags::WASD_CONTROLLED, false);
			}
			$props->setVector3(EntityMetadataProperties::RIDER_SEAT_POSITION, Vector3::zero());
			$rider->sendData(null, $props->getDirty());
			$props->clearDirtyProperties();

			$this->broadcastLink(EntityLink::TYPE_REMOVE, $rider);

			$dismountPos = $this->location->add(0.0, 0.5, 0.0);
			if($rider instanceof Player){
				if($rider->isConnected()){
					$rider->teleport($dismountPos);
				}
			}else{
				$rider->setHasGravity($this->riderHadGravity);
				$rider->teleport($dismountPos);
			}
		}
	}

	public function onInteract(Player $player, Vector3 $clickPos) : bool{
		if($this->rider !== null || $player->isSneaking()){
			return false;
		}
		return $this->mount($player);
	}

	protected function sendSpawnPacket(Player $player) : void{
		$links = [];
		if($this->rider !== null && !$this->rider->isClosed()){
			$links[] = new EntityLink(
				$this->getId(),
				$this->rider->getId(),
				EntityLink::TYPE_RIDER,
				true,
				false,
				0.0
			);
		}
		$player->getNetworkSession()->sendDataPacket(AddActorPacket::create(
			$this->getId(),
			$this->getId(),
			static::getNetworkTypeId(),
			$this->getOffsetPosition($this->location->asVector3()),
			$this->getMotion(),
			$this->location->pitch,
			$this->location->yaw,
			$this->location->yaw,
			$this->location->yaw,
			array_map(
				static fn(Attribute $attr) : NetworkAttribute => new NetworkAttribute($attr->getId(), $attr->getMinValue(), $attr->getMaxValue(), $attr->getValue()),
				array_values($this->attributeMap->getAll())
			),
			$this->getAllNetworkData(),
			new PropertySyncData([], []),
			$links,
			null
		));
	}

	protected function onPoweredActivatorRail() : void{
		if($this->rider !== null){
			$this->dismountRider(true);
		}
	}

	protected function onNearbyEntityCollision(Entity $entity) : bool{
		if($entity === $this->rider){
			return true;
		}
		if(
			$this->rider === null
			&& $this->dismountCooldown <= 0
			&& $entity instanceof Living
			&& !$entity instanceof Player
			&& $entity->isAlive()
			&& !$entity->isFlaggedForDespawn()
			&& !MinecartRegistry::isRiding($entity->getId())
		){
			$this->mount($entity);
			return true;
		}
		return false;
	}

	protected function applyRailControl(Vector3 $railPos, BaseRail $rail) : void{
		if($this->rider instanceof Player && $this->riderForwardInput > 0.01){
			$yawRad = deg2rad($this->rider->getLocation()->yaw);
			$this->motion = new Vector3(
				$this->motion->x - sin($yawRad) * 0.02,
				$this->motion->y,
				$this->motion->z + cos($yawRad) * 0.02
			);
		}
	}

	protected function getRailDrag() : float{
		return $this->rider !== null ? 0.997 : 0.96;
	}

	protected function onMinecartTick(int $tickDiff) : bool{
		if($this->dismountCooldown > 0){
			$this->dismountCooldown = max(0, $this->dismountCooldown - $tickDiff);
		}

		$rider = $this->rider;
		if($rider !== null){
			if(
				$rider->isClosed()
				|| !$rider->isAlive()
				|| $rider->isFlaggedForDespawn()
				|| $rider->getWorld() !== $this->getWorld()
				|| ($rider instanceof Player && !$rider->isConnected())
			){
				$this->dismountRider();
				return false;
			}

			$this->setForceMovementUpdate();
			if($rider instanceof Player){
				$rider->resetFallDistance();
			}else{
				$rider->teleport($this->location->asVector3());
				$rider->setMotion(Vector3::zero());
				$rider->resetFallDistance();
			}
			return true;
		}

		return $this->dismountCooldown > 0;
	}

	protected function onDestroyMinecart(bool $dropCartItem) : void{
		$this->dismountRider();
		if($dropCartItem){
			$this->getWorld()->dropItem($this->location, VanillaItems::MINECART());
		}
	}

	protected function onDispose() : void{
		$this->dismountRider();
		parent::onDispose();
	}

	private function broadcastLink(int $linkType, Living $rider) : void{
		$pk = SetActorLinkPacket::create(new EntityLink(
			$this->getId(),
			$rider->getId(),
			$linkType,
			true,
			$rider instanceof Player,
			0.0
		));
		$recipients = $this->getViewers();
		if($rider instanceof Player && $rider->isConnected()){
			$recipients[spl_object_id($rider)] = $rider;
		}
		NetworkBroadcastUtils::broadcastPackets($recipients, [$pk]);
	}
}
