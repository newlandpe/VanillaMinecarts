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

namespace Newlandpe\VanillaMinecarts\listener;

use Newlandpe\VanillaMinecarts\entity\AbstractMinecart;
use Newlandpe\VanillaMinecarts\entity\Minecart;
use Newlandpe\VanillaMinecarts\inventory\MinecartInventory;
use Newlandpe\VanillaMinecarts\MinecartRegistry;
use pocketmine\block\BaseRail;
use pocketmine\entity\Location;
use pocketmine\event\entity\EntityDeathEvent;
use pocketmine\event\entity\EntityTeleportEvent;
use pocketmine\event\Listener;
use pocketmine\event\player\PlayerInteractEvent;
use pocketmine\event\player\PlayerJoinEvent;
use pocketmine\event\player\PlayerQuitEvent;
use pocketmine\event\server\DataPacketReceiveEvent;
use pocketmine\inventory\Inventory;
use pocketmine\item\VanillaItems;
use pocketmine\network\mcpe\protocol\ContainerOpenPacket;
use pocketmine\network\mcpe\protocol\InteractPacket;
use pocketmine\network\mcpe\protocol\PlayerAuthInputPacket;
use pocketmine\network\mcpe\protocol\types\inventory\WindowTypes;
use pocketmine\network\mcpe\protocol\types\PlayerAuthInputFlags;

/**
 * Handles minecart placement, native chest minecart window callbacks,
 * rider movement/dismount packets, and lifecycle cleanup.
 */
final class MinecartListener implements Listener{

	public function onPlayerJoin(PlayerJoinEvent $event) : void{
		$event->getPlayer()->getNetworkSession()->getInvManager()?->getContainerOpenCallbacks()->add(
			static function(int $id, Inventory $inventory) : ?array{
				if($inventory instanceof MinecartInventory){
					return [ContainerOpenPacket::entityInv($id, WindowTypes::CONTAINER, $inventory->getMinecart()->getId())];
				}
				return null;
			}
		);
	}

	public function onPlayerInteract(PlayerInteractEvent $event) : void{
		if($event->getAction() !== PlayerInteractEvent::RIGHT_CLICK_BLOCK){
			return;
		}
		$item = $event->getItem();
		$block = $event->getBlock();
		if(!$item->equals(VanillaItems::MINECART(), false, false) || !$block instanceof BaseRail){
			return;
		}

		$event->cancel();
		$pos = $block->getPosition();
		$minecart = new Minecart(Location::fromObject($pos->add(0.5, 0.0625, 0.5), $pos->getWorld(), AbstractMinecart::yawForRail($block), 0.0));
		$minecart->spawnToAll();

		$player = $event->getPlayer();
		if($player->hasFiniteResources()){
			$item->pop();
			$player->getInventory()->setItemInHand($item);
		}
	}

	public function onPacketReceive(DataPacketReceiveEvent $event) : void{
		$player = $event->getOrigin()->getPlayer();
		if($player === null){
			return;
		}
		$cart = MinecartRegistry::getByRiderId($player->getId());
		if($cart === null){
			return;
		}

		$packet = $event->getPacket();
		if($packet instanceof PlayerAuthInputPacket){
			$cart->setRiderForwardInput($packet->getMoveVecZ());
			if($packet->getInputFlags()->get(PlayerAuthInputFlags::START_SNEAKING)){
				$cart->dismountRider();
			}
		}elseif($packet instanceof InteractPacket && $packet->action === InteractPacket::ACTION_LEAVE_VEHICLE){
			if($cart->getId() === $packet->targetActorRuntimeId){
				$cart->dismountRider();
			}
		}
	}

	public function onPlayerQuit(PlayerQuitEvent $event) : void{
		MinecartRegistry::getByRiderId($event->getPlayer()->getId())?->dismountRider();
	}

	public function onEntityDeath(EntityDeathEvent $event) : void{
		MinecartRegistry::getByRiderId($event->getEntity()->getId())?->dismountRider();
	}

	public function onEntityTeleport(EntityTeleportEvent $event) : void{
		$entity = $event->getEntity();
		$cart = MinecartRegistry::getByRiderId($entity->getId());
		if($cart === null){
			return;
		}
		$to = $event->getTo();
		if($to->getWorld() !== $cart->getWorld() || $to->distanceSquared($cart->getLocation()) > 6.25){
			$cart->dismountRider();
		}
	}
}
