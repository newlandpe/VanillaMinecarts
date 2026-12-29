<img src=".github/logo.png" align="right" width="128" alt="VanillaMinecarts logo">

# VanillaMinecarts

[![Build](https://github.com/newlandpe/VanillaMinecarts/actions/workflows/build.yml/badge.svg)](https://github.com/newlandpe/VanillaMinecarts/actions/workflows/build.yml)

A PocketMine-MP 5.x plugin that implements vanilla rideable minecarts (`minecraft:minecart`), chest minecarts (`minecraft:chest_minecart`), hopper minecarts (`minecraft:hopper_minecart`), and TNT minecarts (`minecraft:tnt_minecart`) with rail physics, native container UI, hoppers, redstone rails, and mob pickup.

> [!NOTE]
> **Why This Plugin Exists**
>
> `VanillaMinecarts` is intended for PocketMine-MP 5.x and forks such as Axolotl-PM that do not implement vanilla gameplay features out of the box. It fills that gap at the plugin layer and will become unnecessary as soon as native vanilla minecart support is implemented in the server core itself.

## Features

- **Rideable Minecarts:** Place `minecraft:minecart` on any rail, right-click to mount, accelerate forward with `W`, and dismount with `Shift`. Supports full multiplayer synchronization via `SetActorLinkPacket` and `AddActorPacket` links.
- **Chest Minecarts:** Registers the real `minecraft:chest_minecart` item (serialization, `StringToItemParser`, creative inventory, and shapeless crafting recipe from a chest + minecart), persists contents in NBT, and opens the native 27-slot entity container UI via `InventoryManager::getContainerOpenCallbacks()`.
- **Hopper Minecarts:** Registers `minecraft:hopper_minecart` (netId `536`, shapeless recipe from a hopper + minecart) with a persistent 5-slot native hopper UI (`WindowTypes::HOPPER`), sucks up nearby `ItemEntity` drops, pulls items from containers and furnace results above, outputs into unpowered hoppers below, and toggles enabled state (`Enabled` NBT tag) via activator rails.
- **TNT Minecarts:** Registers `minecraft:tnt_minecart` (netId `535`, shapeless recipe from TNT + minecart) with persistent `TNTFuse` countdown (`80` ticks), priming via powered activator rails or fire/lava/explosions/burning projectiles, instant detonation on falls of `>= 3` blocks, and speed-scaled explosion radius.
- **Full Rail Physics:** Supports all 10 rail shapes (straight, curved, and ascending slopes), rail centering, slope gravity, powered rail acceleration and block-stop launching, unpowered rail braking, hurt wobble metadata, and entity-to-entity pushing.
- **Detector & Activator Rails:** Activates `DetectorRail` blocks while a cart overlaps them (clearing only when no other cart remains); `ActivatorRail` ejects riders from rideable carts, toggles hopper minecarts (powered disables, unpowered re-enables), and primes TNT minecarts.
- **Hopper Integration:** Pulls items from chest minecarts into hoppers below and pushes items from hoppers above or adjacent into chest minecarts every 8 ticks when unpowered.
- **Mob Pickup:** Empty rideable minecarts automatically pick up nearby non-player `Living` entities on collision and keep them mounted across movement ticks until dismounted or destroyed.

## Installation

Install VanillaMinecarts on your PocketMine-MP server by following these steps:

1. Download `VanillaMinecarts.phar` from the [Build workflow artifacts](https://github.com/newlandpe/VanillaMinecarts/actions/workflows/build.yml) or the [Releases page](https://github.com/newlandpe/VanillaMinecarts/releases).
2. Place `VanillaMinecarts.phar` into your server's `plugins/` directory.
3. Restart your server.

## Contributing

Contributions are welcome and appreciated! Here's how you can contribute:

1. Fork the project
2. Create your feature branch (`git checkout -b feature/AmazingFeature`)
3. Commit your changes (`git commit -m 'Add some AmazingFeature'`)
4. Push to the branch (`git push origin feature/AmazingFeature`)
5. Open a Pull Request

Please make sure to update tests as appropriate and adhere to the existing coding style.

## License

This project is licensed under the CSSM Unlimited License v2.0 (CSSM-ULv2). Please note that this is a custom license. See the [LICENSE](LICENSE) file for details.
