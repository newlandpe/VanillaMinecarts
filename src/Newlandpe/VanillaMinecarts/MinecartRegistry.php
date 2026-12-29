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

use Newlandpe\VanillaMinecarts\entity\Minecart;

/**
 * Tracks active rider entity IDs to their mounted Minecart instance for O(1) lookups.
 */
final class MinecartRegistry{

	/** @var array<int, Minecart> */
	private static array $byRiderId = [];

	private function __construct(){}

	public static function bind(int $riderId, Minecart $cart) : void{
		self::$byRiderId[$riderId] = $cart;
	}

	public static function unbind(int $riderId, Minecart $cart) : void{
		if(isset(self::$byRiderId[$riderId]) && self::$byRiderId[$riderId] === $cart){
			unset(self::$byRiderId[$riderId]);
		}
	}

	public static function getByRiderId(int $riderId) : ?Minecart{
		$cart = self::$byRiderId[$riderId] ?? null;
		if($cart !== null && ($cart->isClosed() || $cart->isFlaggedForDespawn())){
			unset(self::$byRiderId[$riderId]);
			return null;
		}
		return $cart;
	}

	public static function isRiding(int $riderId) : bool{
		return self::getByRiderId($riderId) !== null;
	}

	public static function clear() : void{
		self::$byRiderId = [];
	}
}
