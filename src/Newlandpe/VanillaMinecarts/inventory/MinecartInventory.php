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

use Newlandpe\VanillaMinecarts\entity\ChestMinecart;
use pocketmine\inventory\SimpleInventory;
use pocketmine\player\Player;

/**
 * 27-slot entity-backed inventory bound to a ChestMinecart instance.
 */
final class MinecartInventory extends SimpleInventory{

	public function __construct(private readonly ChestMinecart $minecart){
		parent::__construct(27);
	}

	public function getMinecart() : ChestMinecart{
		return $this->minecart;
	}

	public function onClose(Player $who) : void{
		parent::onClose($who);
	}
}
