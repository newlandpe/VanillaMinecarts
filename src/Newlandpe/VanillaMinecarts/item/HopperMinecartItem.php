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

namespace Newlandpe\VanillaMinecarts\item;

use Newlandpe\VanillaMinecarts\entity\AbstractMinecart;
use Newlandpe\VanillaMinecarts\entity\HopperMinecart;
use pocketmine\block\BaseRail;
use pocketmine\block\Block;
use pocketmine\block\VanillaBlocks;
use pocketmine\crafting\CraftingManager;
use pocketmine\crafting\ExactRecipeIngredient;
use pocketmine\crafting\ShapelessRecipe;
use pocketmine\crafting\ShapelessRecipeType;
use pocketmine\data\bedrock\item\ItemTypeNames;
use pocketmine\data\bedrock\item\SavedItemData;
use pocketmine\entity\Location;
use pocketmine\inventory\CreativeCategory;
use pocketmine\inventory\CreativeInventory;
use pocketmine\item\Item;
use pocketmine\item\ItemIdentifier;
use pocketmine\item\ItemTypeIds;
use pocketmine\item\ItemUseResult;
use pocketmine\item\StringToItemParser;
use pocketmine\item\VanillaItems;
use pocketmine\math\Vector3;
use pocketmine\player\Player;
use pocketmine\world\format\io\GlobalItemDataHandlers;

/**
 * Custom PocketMine-MP item representing minecraft:hopper_minecart.
 */
final class HopperMinecartItem extends Item{

	private static ?int $registeredTypeId = null;
	private static bool $registered = false;

	public static function create() : self{
		if(self::$registeredTypeId === null){
			self::$registeredTypeId = ItemTypeIds::newId();
		}
		return new self(new ItemIdentifier(self::$registeredTypeId), "Minecart with Hopper");
	}

	public static function register() : void{
		if(self::$registered){
			return;
		}
		self::$registered = true;

		$item = self::create();

		GlobalItemDataHandlers::getDeserializer()->map(
			ItemTypeNames::HOPPER_MINECART,
			static fn() : self => self::create()
		);
		GlobalItemDataHandlers::getSerializer()->map(
			$item,
			static fn() : SavedItemData => new SavedItemData(ItemTypeNames::HOPPER_MINECART)
		);

		$parser = StringToItemParser::getInstance();
		$parser->override("hopper_minecart", static fn() : self => self::create());
		$parser->override("minecart_with_hopper", static fn() : self => self::create());

		$creative = CreativeInventory::getInstance();
		if(!$creative->contains($item)){
			$group = null;
			$vanillaMinecart = VanillaItems::MINECART();
			foreach($creative->getAllEntries() as $entry){
				if($entry->getItem()->equals($vanillaMinecart, false, false)){
					$group = $entry->getGroup();
					break;
				}
			}
			$creative->add($item, CreativeCategory::ITEMS, $group);
		}
	}

	public static function registerRecipe(CraftingManager $manager) : void{
		$manager->registerShapelessRecipe(new ShapelessRecipe(
			[
				new ExactRecipeIngredient(VanillaBlocks::HOPPER()->asItem()),
				new ExactRecipeIngredient(VanillaItems::MINECART()),
			],
			[self::create()],
			ShapelessRecipeType::CRAFTING
		));
	}

	public function getMaxStackSize() : int{
		return 1;
	}

	public function onInteractBlock(Player $player, Block $blockReplace, Block $blockClicked, int $face, Vector3 $clickVector, array &$returnedItems) : ItemUseResult{
		if(!$blockClicked instanceof BaseRail){
			return ItemUseResult::NONE;
		}

		$pos = $blockClicked->getPosition();
		$minecart = new HopperMinecart(Location::fromObject($pos->add(0.5, 0.0625, 0.5), $pos->getWorld(), AbstractMinecart::yawForRail($blockClicked), 0.0));
		$minecart->spawnToAll();

		if($player->hasFiniteResources()){
			$this->pop();
		}
		return ItemUseResult::SUCCESS;
	}
}
