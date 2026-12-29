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

use pocketmine\block\ActivatorRail;
use pocketmine\block\BaseRail;
use pocketmine\block\DetectorRail;
use pocketmine\block\PoweredRail;
use pocketmine\block\Rail;
use pocketmine\block\StraightOnlyRail;
use pocketmine\data\bedrock\block\BlockLegacyMetadata;
use pocketmine\entity\Entity;
use pocketmine\entity\EntitySizeInfo;
use pocketmine\entity\Living;
use pocketmine\event\entity\EntityDamageByEntityEvent;
use pocketmine\event\entity\EntityDamageEvent;
use pocketmine\math\Vector3;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataCollection;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataFlags;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataProperties;
use pocketmine\player\Player;
use function abs;
use function atan2;
use function fmod;
use function max;
use function min;
use function round;
use function sqrt;
use const M_PI;

/**
 * Shared rail physics, collisions, wobble damage, and detector/activator rail support
 * for all minecart entities.
 */
abstract class AbstractMinecart extends Entity{

	protected const MAX_SPEED = 0.4;
	private const RAIL_OFFSET = 0.0625;
	private const SLOPE_ACCEL = 0.0078125;
	private const POWERED_BOOST = 0.06;

	/**
	 * Rail exit vectors [entry0, exit1] for all 10 vanilla rail shapes.
	 * For ascending shapes, exit1[1] is 1 (the higher end of the slope).
	 *
	 * @var array<int, array{array{int, int, int}, array{int, int, int}}>
	 */
	private const RAIL_EXITS = [
		BlockLegacyMetadata::RAIL_STRAIGHT_NORTH_SOUTH => [[0, 0, -1], [0, 0, 1]],
		BlockLegacyMetadata::RAIL_STRAIGHT_EAST_WEST => [[-1, 0, 0], [1, 0, 0]],
		BlockLegacyMetadata::RAIL_ASCENDING_EAST => [[-1, 0, 0], [1, 1, 0]],
		BlockLegacyMetadata::RAIL_ASCENDING_WEST => [[1, 0, 0], [-1, 1, 0]],
		BlockLegacyMetadata::RAIL_ASCENDING_NORTH => [[0, 0, 1], [0, 1, -1]],
		BlockLegacyMetadata::RAIL_ASCENDING_SOUTH => [[0, 0, -1], [0, 1, 1]],
		BlockLegacyMetadata::RAIL_CURVE_SOUTHEAST => [[0, 0, 1], [1, 0, 0]],
		BlockLegacyMetadata::RAIL_CURVE_SOUTHWEST => [[0, 0, 1], [-1, 0, 0]],
		BlockLegacyMetadata::RAIL_CURVE_NORTHWEST => [[0, 0, -1], [-1, 0, 0]],
		BlockLegacyMetadata::RAIL_CURVE_NORTHEAST => [[0, 0, -1], [1, 0, 0]],
	];

	protected int $hurtTime = 0;
	protected int $hurtDirection = 1;
	protected float $damage = 0.0;
	protected bool $onRail = false;
	private bool $yawFlipped = false;
	private float $slopeInsetX = 0.0;
	private float $slopeInsetZ = 0.0;
	private ?Vector3 $previousRailPos = null;
	private ?Vector3 $activeDetectorRailPos = null;

	/** @return array{array{int, int, int}, array{int, int, int}} */
	public static function railExits(int $shape) : array{
		return self::RAIL_EXITS[$shape] ?? self::RAIL_EXITS[BlockLegacyMetadata::RAIL_STRAIGHT_NORTH_SOUTH];
	}

	public static function yawForRail(BaseRail $rail) : float{
		$shape = ($rail instanceof Rail || $rail instanceof StraightOnlyRail)
			? $rail->getShape()
			: BlockLegacyMetadata::RAIL_STRAIGHT_NORTH_SOUTH;
		[$exit0, $exit1] = self::railExits($shape);
		$dx = (float) ($exit1[0] - $exit0[0]);
		$dz = (float) ($exit1[2] - $exit0[2]);
		$yaw = atan2($dz, $dx) * 180.0 / M_PI;
		return fmod(fmod($yaw, 360.0) + 360.0, 360.0);
	}

	abstract protected function getRailDrag() : float;

	abstract protected function onDestroyMinecart(bool $dropCartItem) : void;

	protected function onMinecartTick(int $tickDiff) : bool{
		return false;
	}

	protected function applyRailControl(Vector3 $railPos, BaseRail $rail) : void{
	}

	protected function onActivatorRail(bool $powered) : void{
		if($powered){
			$this->onPoweredActivatorRail();
		}
	}

	protected function onPoweredActivatorRail() : void{
	}

	protected function clearDetectorRail() : void{
		$this->updateDetectorRail(null);
	}

	/** Return true to skip the default collision push response. */
	protected function onNearbyEntityCollision(Entity $entity) : bool{
		return false;
	}

	protected function getInitialSizeInfo() : EntitySizeInfo{
		return new EntitySizeInfo(0.7, 0.98);
	}

	protected function getInitialDragMultiplier() : float{
		return 0.0;
	}

	protected function getInitialGravity() : float{
		return 0.04;
	}

	public function canBeCollidedWith() : bool{
		return true;
	}

	public function canCollideWith(Entity $entity) : bool{
		return $entity instanceof Player || $entity instanceof self || $entity instanceof Living;
	}

	public function getOffsetPosition(Vector3 $vector3) : Vector3{
		return $vector3->add(0.0, 0.35, 0.0);
	}

	public function onCollideWithPlayer(Player $player) : void{
		$this->setForceMovementUpdate();
		$this->scheduleUpdate();
	}

	protected function initEntity(CompoundTag $nbt) : void{
		parent::initEntity($nbt);
		if($this->motion->lengthSquared() === 0.0){
			$this->setNoClientPredictions(true);
		}
		$this->networkPropertiesDirty = true;
	}

	protected function syncNetworkData(EntityMetadataCollection $properties) : void{
		parent::syncNetworkData($properties);
		$properties->setGenericFlag(EntityMetadataFlags::AFFECTED_BY_GRAVITY, false);
		$properties->setGenericFlag(EntityMetadataFlags::STACKABLE, true);
		$properties->setInt(EntityMetadataProperties::HEALTH, (int) min(40, round($this->damage)));
		$properties->setInt(EntityMetadataProperties::HURT_TIME, $this->hurtTime);
		$properties->setInt(EntityMetadataProperties::HURT_DIRECTION, $this->hurtDirection);
	}

	protected function tryChangeMovement() : void{
		$this->slopeInsetX = $this->slopeInsetZ = 0.0;
		$this->checkEntityCollisions();

		$world = $this->getWorld();
		$pos = $this->location->floor();
		$rail = $world->getBlock($pos);
		if(!$rail instanceof BaseRail){
			$belowPos = $pos->down();
			$below = $world->getBlock($belowPos);
			if($below instanceof BaseRail){
				$pos = $belowPos;
				$rail = $below;
			}
		}

		$this->updateDetectorRail($rail instanceof DetectorRail ? $pos : null);

		$this->onRail = $rail instanceof BaseRail;
		if($rail instanceof BaseRail){
			$this->moveOnRail($pos, $rail);
			$this->previousRailPos = $pos;
			if($rail instanceof ActivatorRail){
				$this->onActivatorRail($rail->isPowered());
			}
		}else{
			$this->previousRailPos = null;
			if($this->motion->x * $this->motion->x + $this->motion->z * $this->motion->z > 0.001){
				$this->updateYawFromDirection($this->motion->x, $this->motion->z);
			}
			$friction = $this->onGround ? 0.5 : 0.95;
			$this->motion = new Vector3(
				$this->motion->x * $friction,
				$this->motion->y - $this->gravity,
				$this->motion->z * $friction
			);
		}
	}

	protected function entityBaseTick(int $tickDiff = 1) : bool{
		$hasUpdate = parent::entityBaseTick($tickDiff);

		if($this->hurtTime > 0){
			$this->hurtTime = max(0, $this->hurtTime - $tickDiff);
			$this->networkPropertiesDirty = true;
		}
		if($this->damage > 0.0){
			$this->damage = max(0.0, $this->damage - (float) $tickDiff);
			$this->networkPropertiesDirty = true;
		}

		$childUpdate = $this->onMinecartTick($tickDiff);
		if($this->onRail && ($childUpdate || $this->motion->lengthSquared() > 0.00001)){
			$this->setForceMovementUpdate();
		}

		return $hasUpdate
			|| $childUpdate
			|| $this->hurtTime > 0
			|| $this->damage > 0.0
			|| $this->activeDetectorRailPos !== null
			|| $this->motion->lengthSquared() > 0.00001;
	}

	public function attack(EntityDamageEvent $source) : void{
		if($this->isClosed() || $this->isFlaggedForDespawn()){
			return;
		}
		$source->call();
		if($source->isCancelled()){
			return;
		}

		if($source instanceof EntityDamageByEntityEvent){
			$damager = $source->getDamager();
			if($damager instanceof Player && $damager->isCreative()){
				$this->destroyMinecart(false);
				return;
			}
		}

		$this->hurtDirection = -$this->hurtDirection;
		$this->hurtTime = 9;
		$this->damage += $source->getFinalDamage() * 10.0;
		$this->networkPropertiesDirty = true;
		$this->scheduleUpdate();

		if($this->damage > 40.0){
			$this->destroyMinecart(true);
		}
	}

	public function destroyMinecart(bool $dropCartItem) : void{
		if($this->isClosed() || $this->isFlaggedForDespawn()){
			return;
		}
		$this->updateDetectorRail(null);
		$this->onDestroyMinecart($dropCartItem);
		$this->flagForDespawn();
	}

	protected function onDispose() : void{
		$this->updateDetectorRail(null);
		parent::onDispose();
	}

	protected function move(float $dx, float $dy, float $dz) : void{
		if($this->slopeInsetX === 0.0 && $this->slopeInsetZ === 0.0){
			parent::move($dx, $dy, $dz);
			return;
		}

		// Only the wheels follow the incline. The body overhangs the next support block.
		$this->boundingBox = $this->boundingBox->contractedCopy($this->slopeInsetX, 0.0, $this->slopeInsetZ);
		try{
			parent::move($dx, $dy, $dz);
		}finally{
			$this->recalculateBoundingBox();
			$this->slopeInsetX = $this->slopeInsetZ = 0.0;
		}
	}

	private function moveOnRail(Vector3 $railPos, BaseRail $rail) : void{
		$this->resetFallDistance();
		$shape = ($rail instanceof Rail || $rail instanceof StraightOnlyRail)
			? $rail->getShape()
			: BlockLegacyMetadata::RAIL_STRAIGHT_NORTH_SOUTH;
		[$exit0, $exit1] = self::railExits($shape);

		$mx = $this->motion->x;
		$mz = $this->motion->z;
		if($rail instanceof PoweredRail && !$rail->isPowered()){
			$brake = $mx * $mx + $mz * $mz < 0.0009 ? 0.0 : 0.5;
			$this->setRailMotion($railPos, $exit1, $mx * $brake, $mz * $brake);
			return;
		}

		// Gravity along ascending slopes pulls downhill toward exit0
		if($exit1[1] !== 0){
			$mx -= $exit1[0] * self::SLOPE_ACCEL;
			$mz -= $exit1[2] * self::SLOPE_ACCEL;
		}

		$this->motion = new Vector3($mx, $this->motion->y, $mz);
		$this->applyRailControl($railPos, $rail);
		$mx = $this->motion->x;
		$mz = $this->motion->z;

		$dx = (float) ($exit1[0] - $exit0[0]);
		$dz = (float) ($exit1[2] - $exit0[2]);
		$railLen = sqrt($dx * $dx + $dz * $dz);
		$speed = 0.0;
		if($railLen > 0.0){
			$reverse = $mx * $dx + $mz * $dz < 0.0;
			// The diagonals of consecutive bends in a U-turn are perpendicular.
			// Use the actual entry edge before rider input can reverse the turn.
			if($dx !== 0.0 && $dz !== 0.0 && $this->previousRailPos !== null){
				$fromX = $this->previousRailPos->x - $railPos->x;
				$fromZ = $this->previousRailPos->z - $railPos->z;
				if($fromX == $exit0[0] && $fromZ == $exit0[2]){
					$reverse = false;
				}elseif($fromX == $exit1[0] && $fromZ == $exit1[2]){
					$reverse = true;
				}
			}
			if($reverse){
				$dx = -$dx;
				$dz = -$dz;
			}
			$speed = min(self::MAX_SPEED, sqrt($mx * $mx + $mz * $mz));
			$mx = ($speed * $dx) / $railLen;
			$mz = ($speed * $dz) / $railLen;
			if($speed > 0.01){
				$this->updateYawFromDirection($dx, $dz);
			}
		}

		// Project position onto the rail segment and pull gently toward its centerline
		$p0x = $railPos->x + 0.5 + $exit0[0] * 0.5;
		$p0z = $railPos->z + 0.5 + $exit0[2] * 0.5;
		$p1x = $railPos->x + 0.5 + $exit1[0] * 0.5;
		$p1z = $railPos->z + 0.5 + $exit1[2] * 0.5;
		$spanX = $p1x - $p0x;
		$spanZ = $p1z - $p0z;
		$spanLenSq = $spanX * $spanX + $spanZ * $spanZ;

		$progress = 0.5;
		if($spanLenSq > 0.0){
			$progress = (($this->location->x - $p0x) * $spanX + ($this->location->z - $p0z) * $spanZ) / $spanLenSq;
		}
		$targetX = $p0x + $spanX * $progress;
		$targetZ = $p0z + $spanZ * $progress;

		$mx += ($targetX - $this->location->x) * 0.4;
		$mz += ($targetZ - $this->location->z) * 0.4;

		if($rail instanceof PoweredRail && $rail->isPowered()){
			$speed = sqrt($mx * $mx + $mz * $mz);
			if($speed > 0.01){
				$boosted = min(self::MAX_SPEED, $speed + self::POWERED_BOOST);
				$mx = ($mx / $speed) * $boosted;
				$mz = ($mz / $speed) * $boosted;
			}else{
				$world = $this->getWorld();
				if($shape === BlockLegacyMetadata::RAIL_STRAIGHT_EAST_WEST){
					$westSolid = $world->getBlock($railPos->west())->isSolid();
					$eastSolid = $world->getBlock($railPos->east())->isSolid();
					if($westSolid && !$eastSolid){
						$mx = 0.02;
					}elseif($eastSolid && !$westSolid){
						$mx = -0.02;
					}
				}elseif($shape === BlockLegacyMetadata::RAIL_STRAIGHT_NORTH_SOUTH){
					$northSolid = $world->getBlock($railPos->north())->isSolid();
					$southSolid = $world->getBlock($railPos->south())->isSolid();
					if($northSolid && !$southSolid){
						$mz = 0.02;
					}elseif($southSolid && !$northSolid){
						$mz = -0.02;
					}
				}
			}
		}

		$drag = $this->getRailDrag();
		$this->setRailMotion($railPos, $exit1, $mx * $drag, $mz * $drag);
	}

	/** @param array{int, int, int} $exit */
	private function setRailMotion(Vector3 $railPos, array $exit, float $mx, float $mz) : void{
		$targetY = $railPos->y + self::RAIL_OFFSET;
		if($exit[1] !== 0){
			// PocketMine resolves Y before X/Z. Project the destination onto the uphill axis.
			$x = $this->location->x + $mx - ($railPos->x + 0.5);
			$z = $this->location->z + $mz - ($railPos->z + 0.5);
			$progress = 0.5 + $x * $exit[0] + $z * $exit[2];
			$targetY += max(0.0, min(1.0, $progress));

			// Keep the full hitbox when a wall blocks the upper exit.
			if(!$this->getWorld()->getBlock($railPos->add($exit[0], 1, $exit[2]))->isSolid()){
				$inset = $this->size->getWidth() / 2 - self::RAIL_OFFSET;
				$this->slopeInsetX = abs($exit[0]) * $inset;
				$this->slopeInsetZ = abs($exit[2]) * $inset;
			}
		}
		$this->motion = new Vector3($mx, $targetY - $this->location->y, $mz);
	}

	private function updateYawFromDirection(float $dx, float $dz) : void{
		$yaw = atan2($dz, $dx) * 180.0 / M_PI;
		if($this->yawFlipped){
			$yaw += 180.0;
		}
		$delta = fmod($yaw - $this->location->yaw + 540.0, 360.0) - 180.0;
		if($delta < -170.0 || $delta >= 170.0){
			$yaw += 180.0;
			$this->yawFlipped = !$this->yawFlipped;
		}
		$yaw = fmod(fmod($yaw, 360.0) + 360.0, 360.0);
		$this->setRotation($yaw, $this->location->pitch);
	}

	private function checkEntityCollisions() : void{
		$bb = $this->boundingBox->expandedCopy(0.2, 0.0, 0.2);
		foreach($this->getWorld()->getNearbyEntities($bb, $this) as $entity){
			if(!$entity->isAlive() || $entity->isFlaggedForDespawn()){
				continue;
			}
			if($this->onNearbyEntityCollision($entity)){
				continue;
			}
			if(($entity instanceof Player && !$entity->isSpectator()) || $entity instanceof self){
				$dx = $this->location->x - $entity->getLocation()->x;
				$dz = $this->location->z - $entity->getLocation()->z;
				$dist = max(abs($dx), abs($dz));
				if($dist >= 0.01){
					$dist = sqrt($dist);
					$dx /= $dist;
					$dz /= $dist;
					$factor = min(1.0, 1.0 / $dist);
					$this->motion = new Vector3(
						$this->motion->x + $dx * $factor * 0.08,
						$this->motion->y,
						$this->motion->z + $dz * $factor * 0.08
					);
					$this->setForceMovementUpdate();
					$this->scheduleUpdate();
				}
			}
		}
	}

	private function updateDetectorRail(?Vector3 $newPos) : void{
		$oldPos = $this->activeDetectorRailPos;
		if($oldPos !== null && ($newPos === null || !$oldPos->equals($newPos))){
			$world = $this->getWorld();
			$oldBlock = $world->getBlock($oldPos);
			if($oldBlock instanceof DetectorRail && $oldBlock->isActivated()){
				$stillOccupied = false;
				$box = $this->boundingBox->expandedCopy(0.2, 0.2, 0.2);
				$box->minX = $oldPos->x;
				$box->minY = $oldPos->y;
				$box->minZ = $oldPos->z;
				$box->maxX = $oldPos->x + 1.0;
				$box->maxY = $oldPos->y + 1.0;
				$box->maxZ = $oldPos->z + 1.0;
				foreach($world->getNearbyEntities($box, $this) as $entity){
					if($entity instanceof self && !$entity->isFlaggedForDespawn()){
						$stillOccupied = true;
						break;
					}
				}
				if(!$stillOccupied){
					$world->setBlock($oldPos, $oldBlock->setActivated(false), true);
				}
			}
			$this->activeDetectorRailPos = null;
		}

		if($newPos !== null && ($this->activeDetectorRailPos === null || !$this->activeDetectorRailPos->equals($newPos))){
			$world = $this->getWorld();
			$newBlock = $world->getBlock($newPos);
			if($newBlock instanceof DetectorRail){
				if(!$newBlock->isActivated()){
					$world->setBlock($newPos, $newBlock->setActivated(true), true);
				}
				$this->activeDetectorRailPos = $newPos->asVector3();
			}
		}
	}
}
