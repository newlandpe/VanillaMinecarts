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

namespace Newlandpe\VanillaMinecarts\inventory;

use Newlandpe\VanillaMinecarts\entity\AbstractMinecart;
use pocketmine\inventory\SimpleInventory;
use pocketmine\network\mcpe\protocol\types\inventory\WindowTypes;
use pocketmine\player\Player;

/**
 * Entity-backed inventory bound to a container minecart (chest or hopper).
 */
final class MinecartInventory extends SimpleInventory{

	public function __construct(
		private readonly AbstractMinecart $minecart,
		int $size = 27,
		private readonly int $windowType = WindowTypes::CONTAINER
	){
		parent::__construct($size);
	}

	public function getMinecart() : AbstractMinecart{
		return $this->minecart;
	}

	public function getWindowType() : int{
		return $this->windowType;
	}

	public function onClose(Player $who) : void{
		parent::onClose($who);
	}
}
