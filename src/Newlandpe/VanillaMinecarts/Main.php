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

namespace Newlandpe\VanillaMinecarts;

use Newlandpe\VanillaMinecarts\entity\ChestMinecart;
use Newlandpe\VanillaMinecarts\entity\HopperMinecart;
use Newlandpe\VanillaMinecarts\entity\Minecart;
use Newlandpe\VanillaMinecarts\entity\TntMinecart;
use Newlandpe\VanillaMinecarts\item\ChestMinecartItem;
use Newlandpe\VanillaMinecarts\item\HopperMinecartItem;
use Newlandpe\VanillaMinecarts\item\TntMinecartItem;
use Newlandpe\VanillaMinecarts\listener\MinecartListener;
use pocketmine\entity\EntityDataHelper;
use pocketmine\entity\EntityFactory;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\network\mcpe\protocol\types\entity\EntityIds;
use pocketmine\plugin\PluginBase;
use pocketmine\world\World;

final class Main extends PluginBase{

	protected function onLoad() : void{
		ChestMinecartItem::register();
		HopperMinecartItem::register();
		TntMinecartItem::register();

		$entityFactory = EntityFactory::getInstance();
		$entityFactory->register(
			Minecart::class,
			static fn(World $world, CompoundTag $nbt) : Minecart => new Minecart(EntityDataHelper::parseLocation($nbt, $world), $nbt),
			["Minecart", EntityIds::MINECART]
		);
		$entityFactory->register(
			ChestMinecart::class,
			static fn(World $world, CompoundTag $nbt) : ChestMinecart => new ChestMinecart(EntityDataHelper::parseLocation($nbt, $world), $nbt),
			["ChestMinecart", EntityIds::CHEST_MINECART]
		);
		$entityFactory->register(
			HopperMinecart::class,
			static fn(World $world, CompoundTag $nbt) : HopperMinecart => new HopperMinecart(EntityDataHelper::parseLocation($nbt, $world), $nbt),
			["HopperMinecart", EntityIds::HOPPER_MINECART]
		);
		$entityFactory->register(
			TntMinecart::class,
			static fn(World $world, CompoundTag $nbt) : TntMinecart => new TntMinecart(EntityDataHelper::parseLocation($nbt, $world), $nbt),
			["TntMinecart", EntityIds::TNT_MINECART]
		);
	}

	protected function onEnable() : void{
		$crafting = $this->getServer()->getCraftingManager();
		ChestMinecartItem::registerRecipe($crafting);
		HopperMinecartItem::registerRecipe($crafting);
		TntMinecartItem::registerRecipe($crafting);
		$this->getServer()->getPluginManager()->registerEvents(new MinecartListener(), $this);
	}

	protected function onDisable() : void{
		MinecartRegistry::clear();
	}
}
