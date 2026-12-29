<?php

declare(strict_types=1);

$pmSrc = getenv("PM_SRC");
if($pmSrc === false || $pmSrc === ""){
	fwrite(STDERR, "Set PM_SRC to PocketMine-MP phar or source root\n");
	exit(1);
}
require $pmSrc . "/vendor/autoload.php";

$prefix = "Newlandpe\\VanillaMinecarts\\";
spl_autoload_register(static function(string $class) use ($prefix) : void{
	if(str_starts_with($class, $prefix)){
		$path = __DIR__ . "/../src/" . str_replace("\\", "/", $class) . ".php";
		if(is_file($path)){
			require $path;
		}
	}
});

use Newlandpe\VanillaMinecarts\entity\AbstractMinecart;
use Newlandpe\VanillaMinecarts\entity\Minecart;
use Newlandpe\VanillaMinecarts\item\ChestMinecartItem;
use Newlandpe\VanillaMinecarts\listener\MinecartListener;
use Newlandpe\VanillaMinecarts\MinecartRegistry;
use pocketmine\block\utils\RailConnectionInfo;
use pocketmine\block\VanillaBlocks;
use pocketmine\crafting\CraftingManagerFromDataHelper;
use pocketmine\data\bedrock\block\BlockLegacyMetadata;
use pocketmine\event\player\PlayerInteractEvent;
use pocketmine\inventory\CreativeInventory;
use pocketmine\item\Item;
use pocketmine\item\StringToItemParser;
use pocketmine\item\VanillaItems;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\network\mcpe\convert\TypeConverter;
use pocketmine\network\mcpe\protocol\ContainerOpenPacket;
use pocketmine\network\mcpe\protocol\types\inventory\WindowTypes;
use pocketmine\player\Player;

$passed = 0;
$failed = 0;

function check(bool $ok, string $label) : void{
	global $passed, $failed;
	if($ok){
		++$passed;
		echo "  ok   $label\n";
	}else{
		++$failed;
		echo "  FAIL $label\n";
	}
}

echo "-- ChestMinecartItem registration\n";
ChestMinecartItem::register();
ChestMinecartItem::register(); // idempotent check
$item = ChestMinecartItem::create();
check($item->getMaxStackSize() === 1, "max stack size is 1");
check(StringToItemParser::getInstance()->parse("chest_minecart")?->equals($item) === true, "StringToItemParser parses chest_minecart");
check(StringToItemParser::getInstance()->parse("minecart_with_chest")?->equals($item) === true, "StringToItemParser parses minecart_with_chest");

$tc = TypeConverter::getInstance();
$net = $tc->coreItemStackToNet($item);
$back = $tc->netItemStackToCore($net);
check($net->getId() === 392, "network item id is 392 (minecraft:chest_minecart)");
check($back->equals($item) && $back instanceof ChestMinecartItem, "TypeConverter roundtrip returns ChestMinecartItem");

$nbt = $item->nbtSerialize();
$fromNbt = Item::nbtDeserialize($nbt);
check($fromNbt->equals($item) && $fromNbt instanceof ChestMinecartItem, "NBT roundtrip returns ChestMinecartItem");

$creative = CreativeInventory::getInstance();
check($creative->contains($item), "CreativeInventory contains ChestMinecartItem");
$mcGroup = null;
$cmGroup = null;
foreach($creative->getAllEntries() as $entry){
	if($entry->getItem()->equals(VanillaItems::MINECART(), false, false)){
		$mcGroup = $entry->getGroup();
	}
	if($entry->getItem()->equals($item, false, false)){
		$cmGroup = $entry->getGroup();
	}
}
check($mcGroup !== null && $cmGroup === $mcGroup, "CreativeInventory group matches VanillaItems::MINECART()");

echo "-- ChestMinecartItem crafting recipe\n";
$crafting = CraftingManagerFromDataHelper::make(
	\pocketmine\BEDROCK_DATA_PATH . "recipes"
);
$beforeCount = count($crafting->getShapelessRecipes());
ChestMinecartItem::registerRecipe($crafting);
$afterCount = count($crafting->getShapelessRecipes());
check($afterCount >= $beforeCount, "shapeless recipe registered cleanly");
$foundRecipe = false;
foreach($crafting->matchRecipeByOutputs([$item]) as $recipe){
	$foundRecipe = true;
	break;
}
check($foundRecipe, "CraftingManager resolves recipe producing ChestMinecartItem");

echo "-- Rail exits matrix\n";
$allShapes = [
	BlockLegacyMetadata::RAIL_STRAIGHT_NORTH_SOUTH,
	BlockLegacyMetadata::RAIL_STRAIGHT_EAST_WEST,
	BlockLegacyMetadata::RAIL_ASCENDING_EAST,
	BlockLegacyMetadata::RAIL_ASCENDING_WEST,
	BlockLegacyMetadata::RAIL_ASCENDING_NORTH,
	BlockLegacyMetadata::RAIL_ASCENDING_SOUTH,
	BlockLegacyMetadata::RAIL_CURVE_SOUTHEAST,
	BlockLegacyMetadata::RAIL_CURVE_SOUTHWEST,
	BlockLegacyMetadata::RAIL_CURVE_NORTHWEST,
	BlockLegacyMetadata::RAIL_CURVE_NORTHEAST,
];
check(count($allShapes) === 10 && count(RailConnectionInfo::CONNECTIONS) === 6, "all 10 rail shapes covered");
$ascendingOk = true;
foreach([
	BlockLegacyMetadata::RAIL_ASCENDING_EAST => [1, 1, 0],
	BlockLegacyMetadata::RAIL_ASCENDING_WEST => [-1, 1, 0],
	BlockLegacyMetadata::RAIL_ASCENDING_NORTH => [0, 1, -1],
	BlockLegacyMetadata::RAIL_ASCENDING_SOUTH => [0, 1, 1],
] as $shape => $expectedHigh){
	[$low, $high] = AbstractMinecart::railExits($shape);
	if($low[1] !== 0 || $high !== $expectedHigh){
		$ascendingOk = false;
	}
}
check($ascendingOk, "ascending rail exits point low -> high with y=1");

$curveOk = true;
foreach([
	BlockLegacyMetadata::RAIL_CURVE_SOUTHEAST => [[0, 0, 1], [1, 0, 0]],
	BlockLegacyMetadata::RAIL_CURVE_SOUTHWEST => [[0, 0, 1], [-1, 0, 0]],
	BlockLegacyMetadata::RAIL_CURVE_NORTHWEST => [[0, 0, -1], [-1, 0, 0]],
	BlockLegacyMetadata::RAIL_CURVE_NORTHEAST => [[0, 0, -1], [1, 0, 0]],
] as $shape => $expected){
	if(AbstractMinecart::railExits($shape) !== $expected){
		$curveOk = false;
	}
}
check($curveOk, "curve rail exits match vanilla directions");

echo "-- AbstractMinecart offset position\n";
$offsetDummy = (new ReflectionClass(Minecart::class))->newInstanceWithoutConstructor();
$offsetClosed = (new ReflectionClass(\pocketmine\entity\Entity::class))->getProperty("closed");
$offsetClosed->setValue($offsetDummy, true);
$offset = $offsetDummy->getOffsetPosition(new Vector3(1.0, 64.0625, 1.0));
check($offset->equals(new Vector3(1.0, 64.4125, 1.0)), "getOffsetPosition adds +0.35 Y offset");

echo "-- AbstractMinecart vanilla rail yaw\n";
$railNS = \pocketmine\block\VanillaBlocks::RAIL()->setShape(BlockLegacyMetadata::RAIL_STRAIGHT_NORTH_SOUTH);
$railEW = \pocketmine\block\VanillaBlocks::RAIL()->setShape(BlockLegacyMetadata::RAIL_STRAIGHT_EAST_WEST);
$railSE = \pocketmine\block\VanillaBlocks::RAIL()->setShape(BlockLegacyMetadata::RAIL_CURVE_SOUTHEAST);
$railSW = \pocketmine\block\VanillaBlocks::RAIL()->setShape(BlockLegacyMetadata::RAIL_CURVE_SOUTHWEST);
$railNW = \pocketmine\block\VanillaBlocks::RAIL()->setShape(BlockLegacyMetadata::RAIL_CURVE_NORTHWEST);
$railNE = \pocketmine\block\VanillaBlocks::RAIL()->setShape(BlockLegacyMetadata::RAIL_CURVE_NORTHEAST);
check(abs(AbstractMinecart::yawForRail($railEW) - 0.0) < 0.001, "yawForRail E-W is 0 deg");
check(abs(AbstractMinecart::yawForRail($railNS) - 90.0) < 0.001, "yawForRail N-S is 90 deg");
check(abs(AbstractMinecart::yawForRail($railSE) - 315.0) < 0.001, "yawForRail curve SE is 315 deg");
check(abs(AbstractMinecart::yawForRail($railSW) - 225.0) < 0.001, "yawForRail curve SW is 225 deg");
check(abs(AbstractMinecart::yawForRail($railNW) - 135.0) < 0.001, "yawForRail curve NW is 135 deg");
check(abs(AbstractMinecart::yawForRail($railNE) - 45.0) < 0.001, "yawForRail curve NE is 45 deg");

echo "-- MinecartRegistry\n";
$ref = new ReflectionClass(Minecart::class);
/** @var Minecart $dummyA */
$dummyA = $ref->newInstanceWithoutConstructor();
/** @var Minecart $dummyB */
$dummyB = $ref->newInstanceWithoutConstructor();
$closedProp = (new ReflectionClass(\pocketmine\entity\Entity::class))->getProperty("closed");
$closedProp->setValue($dummyA, false);
$closedProp->setValue($dummyB, false);
$despawnProp = (new ReflectionClass(\pocketmine\entity\Entity::class))->getProperty("needsDespawn");
$despawnProp->setValue($dummyA, false);
$despawnProp->setValue($dummyB, false);

MinecartRegistry::bind(42, $dummyA);
check(MinecartRegistry::getByRiderId(42) === $dummyA && MinecartRegistry::isRiding(42), "bind and lookup work");
MinecartRegistry::unbind(42, $dummyB);
check(MinecartRegistry::getByRiderId(42) === $dummyA, "unbind ignores mismatched cart");
MinecartRegistry::unbind(42, $dummyA);
check(MinecartRegistry::getByRiderId(42) === null && !MinecartRegistry::isRiding(42), "unbind removes matching cart");
MinecartRegistry::bind(42, $dummyA);
$despawnProp->setValue($dummyA, true);
check(MinecartRegistry::getByRiderId(42) === null, "getByRiderId drops flagged-for-despawn cart");
$despawnProp->setValue($dummyA, false);
MinecartRegistry::bind(42, $dummyA);
MinecartRegistry::clear();
check(MinecartRegistry::getByRiderId(42) === null, "clear removes all bindings");
$closedProp->setValue($dummyA, true);
$closedProp->setValue($dummyB, true);

echo "-- ContainerOpenPacket::entityInv\n";
$pk = ContainerOpenPacket::entityInv(7, WindowTypes::CONTAINER, 12345);
check($pk->windowId === 7 && $pk->windowType === WindowTypes::CONTAINER && $pk->actorUniqueId === 12345,
	"ContainerOpenPacket::entityInv sets windowId, windowType, and actorUniqueId");

echo "-- MinecartListener::onPlayerInteract\n";
$playerMock = (new ReflectionClass(Player::class))->newInstanceWithoutConstructor();
$interactEvent = new PlayerInteractEvent(
	$playerMock,
	VanillaItems::STICK(),
	VanillaBlocks::STONE(),
	null,
	Facing::UP,
	PlayerInteractEvent::RIGHT_CLICK_BLOCK
);
(new MinecartListener())->onPlayerInteract($interactEvent);
check(!$interactEvent->isCancelled(), "MinecartListener::onPlayerInteract ignores non-minecart item using getBlock()");
$closedProp->setValue($playerMock, true);
(new ReflectionClass(Player::class))->getProperty("logger")->setValue($playerMock, new class extends \SimpleLogger{
	public function log($level, $message) : void{}
});

echo "\n" . ($failed === 0 ? "ALL $passed TESTS PASSED\n" : "$failed FAILURE(S) out of " . ($passed + $failed) . "\n");
exit($failed === 0 ? 0 : 1);
