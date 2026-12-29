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
use Newlandpe\VanillaMinecarts\entity\ChestMinecart;
use Newlandpe\VanillaMinecarts\entity\HopperMinecart;
use Newlandpe\VanillaMinecarts\entity\Minecart;
use Newlandpe\VanillaMinecarts\entity\TntMinecart;
use Newlandpe\VanillaMinecarts\item\ChestMinecartItem;
use Newlandpe\VanillaMinecarts\item\HopperMinecartItem;
use Newlandpe\VanillaMinecarts\item\TntMinecartItem;
use Newlandpe\VanillaMinecarts\listener\MinecartListener;
use Newlandpe\VanillaMinecarts\MinecartRegistry;
use pocketmine\block\Block;
use pocketmine\block\utils\RailConnectionInfo;
use pocketmine\block\VanillaBlocks;
use pocketmine\crafting\CraftingManagerFromDataHelper;
use pocketmine\data\bedrock\block\BlockLegacyMetadata;
use pocketmine\entity\Entity;
use pocketmine\entity\EntitySizeInfo;
use pocketmine\entity\Location;
use pocketmine\event\player\PlayerInteractEvent;
use pocketmine\inventory\CreativeInventory;
use pocketmine\item\Item;
use pocketmine\item\StringToItemParser;
use pocketmine\item\VanillaItems;
use pocketmine\math\AxisAlignedBB;
use pocketmine\math\Facing;
use pocketmine\math\Vector3;
use pocketmine\nbt\tag\CompoundTag;
use pocketmine\network\mcpe\convert\TypeConverter;
use pocketmine\network\mcpe\protocol\ContainerOpenPacket;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataCollection;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataFlags;
use pocketmine\network\mcpe\protocol\types\entity\EntityMetadataProperties;
use pocketmine\network\mcpe\protocol\types\inventory\WindowTypes;
use pocketmine\player\GameMode;
use pocketmine\player\Player;
use pocketmine\timings\Timings;
use pocketmine\world\World;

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

echo "-- HopperMinecartItem registration\n";
HopperMinecartItem::register();
HopperMinecartItem::register(); // idempotent check
$hopperItem = HopperMinecartItem::create();
check($hopperItem->getMaxStackSize() === 1, "hopper minecart max stack size is 1");
check(StringToItemParser::getInstance()->parse("hopper_minecart")?->equals($hopperItem) === true, "StringToItemParser parses hopper_minecart");
check(StringToItemParser::getInstance()->parse("minecart_with_hopper")?->equals($hopperItem) === true, "StringToItemParser parses minecart_with_hopper");

$hopperNet = $tc->coreItemStackToNet($hopperItem);
$hopperBack = $tc->netItemStackToCore($hopperNet);
check($hopperNet->getId() === 536, "network item id is 536 (minecraft:hopper_minecart)");
check($hopperBack->equals($hopperItem) && $hopperBack instanceof HopperMinecartItem, "TypeConverter roundtrip returns HopperMinecartItem");

$hopperNbt = $hopperItem->nbtSerialize();
$hopperFromNbt = Item::nbtDeserialize($hopperNbt);
check($hopperFromNbt->equals($hopperItem) && $hopperFromNbt instanceof HopperMinecartItem, "NBT roundtrip returns HopperMinecartItem");

check($creative->contains($hopperItem), "CreativeInventory contains HopperMinecartItem");
$hmGroup = null;
foreach($creative->getAllEntries() as $entry){
	if($entry->getItem()->equals($hopperItem, false, false)){
		$hmGroup = $entry->getGroup();
	}
}
check($mcGroup !== null && $hmGroup === $mcGroup, "HopperMinecartItem creative group matches VanillaItems::MINECART()");

echo "-- HopperMinecartItem crafting recipe\n";
$beforeHopperCount = count($crafting->getShapelessRecipes());
HopperMinecartItem::registerRecipe($crafting);
$afterHopperCount = count($crafting->getShapelessRecipes());
check($afterHopperCount >= $beforeHopperCount, "hopper minecart shapeless recipe registered cleanly");
$foundHopperRecipe = false;
foreach($crafting->matchRecipeByOutputs([$hopperItem]) as $recipe){
	$foundHopperRecipe = true;
	break;
}
check($foundHopperRecipe, "CraftingManager resolves recipe producing HopperMinecartItem");

echo "-- TntMinecartItem registration\n";
TntMinecartItem::register();
TntMinecartItem::register(); // idempotent check
$tntItem = TntMinecartItem::create();
check($tntItem->getMaxStackSize() === 1, "TNT minecart max stack size is 1");
check(StringToItemParser::getInstance()->parse("tnt_minecart")?->equals($tntItem) === true, "StringToItemParser parses tnt_minecart");
check(StringToItemParser::getInstance()->parse("minecart_with_tnt")?->equals($tntItem) === true, "StringToItemParser parses minecart_with_tnt");

$tntNet = $tc->coreItemStackToNet($tntItem);
$tntBack = $tc->netItemStackToCore($tntNet);
check($tntNet->getId() === 535, "network item id is 535 (minecraft:tnt_minecart)");
check($tntBack->equals($tntItem) && $tntBack instanceof TntMinecartItem, "TypeConverter roundtrip returns TntMinecartItem");

$tntNbt = $tntItem->nbtSerialize();
$tntFromNbt = Item::nbtDeserialize($tntNbt);
check($tntFromNbt->equals($tntItem) && $tntFromNbt instanceof TntMinecartItem, "NBT roundtrip returns TntMinecartItem");

check($creative->contains($tntItem), "CreativeInventory contains TntMinecartItem");
$tmGroup = null;
foreach($creative->getAllEntries() as $entry){
	if($entry->getItem()->equals($tntItem, false, false)){
		$tmGroup = $entry->getGroup();
	}
}
check($mcGroup !== null && $tmGroup === $mcGroup, "TntMinecartItem creative group matches VanillaItems::MINECART()");

echo "-- TntMinecartItem crafting recipe\n";
$beforeTntCount = count($crafting->getShapelessRecipes());
TntMinecartItem::registerRecipe($crafting);
$afterTntCount = count($crafting->getShapelessRecipes());
check($afterTntCount >= $beforeTntCount, "TNT minecart shapeless recipe registered cleanly");
$foundTntRecipe = false;
foreach($crafting->matchRecipeByOutputs([$tntItem]) as $recipe){
	$foundTntRecipe = true;
	break;
}
check($foundTntRecipe, "CraftingManager resolves recipe producing TntMinecartItem");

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

echo "-- AbstractMinecart initial metadata sync on NBT reload\n";
$entityRef = new ReflectionClass(\pocketmine\entity\Entity::class);
$sizeProp = $entityRef->getProperty("size");
$netPropsProp = $entityRef->getProperty("networkProperties");
$motionProp = $entityRef->getProperty("motion");
$getAllNetDataMethod = $entityRef->getMethod("getAllNetworkData");

$makeCartForReload = static function(string $class, Vector3 $motion) use ($offsetClosed, $sizeProp, $netPropsProp, $motionProp, $getAllNetDataMethod) : array{
	$cartRef = new ReflectionClass($class);
	/** @var AbstractMinecart $cart */
	$cart = $cartRef->newInstanceWithoutConstructor();
	$offsetClosed->setValue($cart, true);
	$sizeProp->setValue($cart, new EntitySizeInfo(0.7, 0.98));
	$netPropsProp->setValue($cart, new EntityMetadataCollection());
	$motionProp->setValue($cart, $motion);
	$cartRef->getMethod("initEntity")->invoke($cart, CompoundTag::create()->setByte("OnGround", 1));
	/** @var array<int, \pocketmine\network\mcpe\protocol\types\entity\MetadataProperty> $data */
	$data = $getAllNetDataMethod->invoke($cart);
	return [$cart, $data];
};

[$stationaryCart, $stationaryData] = $makeCartForReload(Minecart::class, Vector3::zero());
$stationaryFlags = isset($stationaryData[EntityMetadataProperties::FLAGS]) ? $stationaryData[EntityMetadataProperties::FLAGS]->getValue() : 0;
check($stationaryCart->hasNoClientPredictions() === true, "stationary Minecart disables client predictions on reload");
check(count($stationaryData) > 0, "stationary Minecart getAllNetworkData() is non-empty");
check(($stationaryFlags & (1 << EntityMetadataFlags::NO_AI)) !== 0, "stationary Minecart sets NO_AI flag");
check(($stationaryFlags & (1 << EntityMetadataFlags::AFFECTED_BY_GRAVITY)) === 0, "stationary Minecart leaves AFFECTED_BY_GRAVITY unset");
check(abs($stationaryData[EntityMetadataProperties::BOUNDING_BOX_HEIGHT]->getValue() - 0.7) < 0.001, "stationary Minecart sets BOUNDING_BOX_HEIGHT=0.7");
check(abs($stationaryData[EntityMetadataProperties::BOUNDING_BOX_WIDTH]->getValue() - 0.98) < 0.001, "stationary Minecart sets BOUNDING_BOX_WIDTH=0.98");
check($stationaryData[EntityMetadataProperties::INTERACTIVE_TAG]->getValue() === "action.interact.ride.minecart", "stationary Minecart sets ride interactive tag");

[$stationaryChestCart, $stationaryChestData] = $makeCartForReload(ChestMinecart::class, Vector3::zero());
$stationaryChestFlags = isset($stationaryChestData[EntityMetadataProperties::FLAGS]) ? $stationaryChestData[EntityMetadataProperties::FLAGS]->getValue() : 0;
check($stationaryChestCart->hasNoClientPredictions() === true, "stationary ChestMinecart disables client predictions on reload");
check(count($stationaryChestData) > 0, "stationary ChestMinecart getAllNetworkData() is non-empty");
check(($stationaryChestFlags & (1 << EntityMetadataFlags::NO_AI)) !== 0, "stationary ChestMinecart sets NO_AI flag");
check(($stationaryChestFlags & (1 << EntityMetadataFlags::AFFECTED_BY_GRAVITY)) === 0, "stationary ChestMinecart leaves AFFECTED_BY_GRAVITY unset");
check($stationaryChestData[EntityMetadataProperties::INTERACTIVE_TAG]->getValue() === "action.interact.opencontainer", "stationary ChestMinecart sets opencontainer interactive tag");
check($stationaryChestData[EntityMetadataProperties::CONTAINER_TYPE]->getValue() === WindowTypes::CONTAINER, "stationary ChestMinecart sets CONTAINER_TYPE");
check($stationaryChestData[EntityMetadataProperties::CONTAINER_BASE_SIZE]->getValue() === 27, "stationary ChestMinecart sets CONTAINER_BASE_SIZE=27");

[$movingCart, $movingData] = $makeCartForReload(Minecart::class, new Vector3(0.2, 0.0, 0.0));
$movingFlags = isset($movingData[EntityMetadataProperties::FLAGS]) ? $movingData[EntityMetadataProperties::FLAGS]->getValue() : 0;
check($movingCart->hasNoClientPredictions() === false, "moving Minecart keeps client predictions enabled on reload");
check(count($movingData) > 0, "moving Minecart getAllNetworkData() is non-empty");
check(($movingFlags & (1 << EntityMetadataFlags::NO_AI)) === 0, "moving Minecart leaves NO_AI flag unset");
check(($movingFlags & (1 << EntityMetadataFlags::AFFECTED_BY_GRAVITY)) === 0, "moving Minecart leaves AFFECTED_BY_GRAVITY unset");

echo "-- HopperMinecart NBT reload and activator rail toggle\n";
[$stationaryHopperCart, $stationaryHopperData] = $makeCartForReload(HopperMinecart::class, Vector3::zero());
$stationaryHopperFlags = isset($stationaryHopperData[EntityMetadataProperties::FLAGS]) ? $stationaryHopperData[EntityMetadataProperties::FLAGS]->getValue() : 0;
check($stationaryHopperCart->hasNoClientPredictions() === true, "stationary HopperMinecart disables client predictions on reload");
check(($stationaryHopperFlags & (1 << EntityMetadataFlags::NO_AI)) !== 0, "stationary HopperMinecart sets NO_AI flag");
check(($stationaryHopperFlags & (1 << EntityMetadataFlags::AFFECTED_BY_GRAVITY)) === 0, "stationary HopperMinecart leaves AFFECTED_BY_GRAVITY unset");
check($stationaryHopperData[EntityMetadataProperties::INTERACTIVE_TAG]->getValue() === "action.interact.opencontainer", "stationary HopperMinecart sets opencontainer interactive tag");
check($stationaryHopperData[EntityMetadataProperties::CONTAINER_TYPE]->getValue() === WindowTypes::MINECART_HOPPER, "stationary HopperMinecart sets CONTAINER_TYPE=MINECART_HOPPER");
check($stationaryHopperData[EntityMetadataProperties::CONTAINER_BASE_SIZE]->getValue() === 5, "stationary HopperMinecart sets CONTAINER_BASE_SIZE=5");
check($stationaryHopperCart->getInventory()->getSize() === 5, "HopperMinecart inventory size is 5");
check($stationaryHopperCart->getInventory()->getWindowType() === WindowTypes::MINECART_HOPPER, "HopperMinecart inventory window type is MINECART_HOPPER");
check($stationaryHopperCart->isEnabled() === true, "HopperMinecart is enabled by default on reload");

$hopperActivatorMethod = (new ReflectionClass(HopperMinecart::class))->getMethod("onActivatorRail");
$hopperActivatorMethod->invoke($stationaryHopperCart, true);
check($stationaryHopperCart->isEnabled() === false, "powered activator rail disables HopperMinecart");
$hopperActivatorMethod->invoke($stationaryHopperCart, false);
check($stationaryHopperCart->isEnabled() === true, "unpowered activator rail re-enables HopperMinecart");

$disabledHopperRef = new ReflectionClass(HopperMinecart::class);
/** @var HopperMinecart $disabledHopperCart */
$disabledHopperCart = $disabledHopperRef->newInstanceWithoutConstructor();
$offsetClosed->setValue($disabledHopperCart, true);
$sizeProp->setValue($disabledHopperCart, new EntitySizeInfo(0.7, 0.98));
$netPropsProp->setValue($disabledHopperCart, new EntityMetadataCollection());
$motionProp->setValue($disabledHopperCart, Vector3::zero());
$disabledHopperRef->getMethod("initEntity")->invoke($disabledHopperCart, CompoundTag::create()->setByte("OnGround", 1)->setByte("Enabled", 0));
check($disabledHopperCart->isEnabled() === false, "HopperMinecart restores Enabled=0 from NBT");

echo "-- TntMinecart NBT reload and priming\n";
[$unprimedTntCart, $unprimedTntData] = $makeCartForReload(TntMinecart::class, Vector3::zero());
$unprimedTntFlags = isset($unprimedTntData[EntityMetadataProperties::FLAGS]) ? $unprimedTntData[EntityMetadataProperties::FLAGS]->getValue() : 0;
check($unprimedTntCart->hasNoClientPredictions() === true, "unprimed TntMinecart disables client predictions on reload");
check($unprimedTntCart->isPrimed() === false && $unprimedTntCart->getFuse() === -1, "unprimed TntMinecart has fuse -1");
check(($unprimedTntFlags & (1 << EntityMetadataFlags::NO_AI)) !== 0, "unprimed TntMinecart sets NO_AI flag");
check(($unprimedTntFlags & (1 << EntityMetadataFlags::AFFECTED_BY_GRAVITY)) === 0, "unprimed TntMinecart leaves AFFECTED_BY_GRAVITY unset");
check(($unprimedTntFlags & (1 << EntityMetadataFlags::IGNITED)) === 0, "unprimed TntMinecart leaves IGNITED unset");
check($unprimedTntData[EntityMetadataProperties::FUSE_LENGTH]->getValue() === -1, "unprimed TntMinecart sends the inactive fuse value -1");

$unprimedTntCart->prime();
check($unprimedTntCart->isPrimed() === true && $unprimedTntCart->getFuse() === TntMinecart::DEFAULT_FUSE, "prime() sets default fuse 80");
$unprimedTntCart->prime(20);
check($unprimedTntCart->getFuse() === TntMinecart::DEFAULT_FUSE, "prime() is idempotent and does not reset fuse");
/** @var array<int, \pocketmine\network\mcpe\protocol\types\entity\MetadataProperty> $primedTntData */
$primedTntData = $getAllNetDataMethod->invoke($unprimedTntCart);
$primedTntFlags = isset($primedTntData[EntityMetadataProperties::FLAGS]) ? $primedTntData[EntityMetadataProperties::FLAGS]->getValue() : 0;
check(($primedTntFlags & (1 << EntityMetadataFlags::IGNITED)) !== 0, "primed TntMinecart sets IGNITED flag");
check($primedTntData[EntityMetadataProperties::FUSE_LENGTH]->getValue() === TntMinecart::DEFAULT_FUSE, "primed TntMinecart sets FUSE_LENGTH=80");

[$zeroFuseCart] = $makeCartForReload(TntMinecart::class, Vector3::zero());
$zeroFuseCart->prime(0);
$zeroFuseData = $getAllNetDataMethod->invoke($zeroFuseCart);
check($zeroFuseCart->isPrimed() && $zeroFuseData[EntityMetadataProperties::FUSE_LENGTH]->getValue() === 0, "a primed zero-tick fuse stays distinct from an inactive fuse");

$reloadedTntRef = new ReflectionClass(TntMinecart::class);
/** @var TntMinecart $reloadedTntCart */
$reloadedTntCart = $reloadedTntRef->newInstanceWithoutConstructor();
$offsetClosed->setValue($reloadedTntCart, true);
$sizeProp->setValue($reloadedTntCart, new EntitySizeInfo(0.7, 0.98));
$netPropsProp->setValue($reloadedTntCart, new EntityMetadataCollection());
$motionProp->setValue($reloadedTntCart, Vector3::zero());
$reloadedTntRef->getMethod("initEntity")->invoke($reloadedTntCart, CompoundTag::create()->setByte("OnGround", 1)->setInt("TNTFuse", 35));
/** @var array<int, \pocketmine\network\mcpe\protocol\types\entity\MetadataProperty> $reloadedTntData */
$reloadedTntData = $getAllNetDataMethod->invoke($reloadedTntCart);
$reloadedTntFlags = isset($reloadedTntData[EntityMetadataProperties::FLAGS]) ? $reloadedTntData[EntityMetadataProperties::FLAGS]->getValue() : 0;
check($reloadedTntCart->isPrimed() === true && $reloadedTntCart->getFuse() === 35, "TntMinecart restores TNTFuse=35 from NBT");
check(($reloadedTntFlags & (1 << EntityMetadataFlags::IGNITED)) !== 0, "reloaded primed TntMinecart sets IGNITED flag");
check($reloadedTntData[EntityMetadataProperties::FUSE_LENGTH]->getValue() === 35, "reloaded primed TntMinecart sets FUSE_LENGTH=35");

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

echo "-- Minecart slope collisions\n";
Timings::init();
$track = new class extends World{
	public int $dx;
	public int $dz;
	public int $shape;
	public string $mode;
	public ?Player $pusher = null;

	public function __construct(){}
	public function isLoaded() : bool{ return true; }
	public function onEntityMoved(Entity $entity) : void{}

	public function getNearbyEntities(AxisAlignedBB $bb, ?Entity $entity = null) : array{
		return $this->pusher === null ? [] : [$this->pusher];
	}

	// Two consecutive ramps with a level approach and exit.
	public function getBlockAt(int $x, int $y, int $z, bool $cached = true, bool $addToCache = true) : Block{
		$i = $this->dx * $x + $this->dz * $z;
		if($y !== max(0, min(2, $i))){
			return VanillaBlocks::AIR();
		}
		if($i === 1 && $this->mode === "wall"){
			return VanillaBlocks::STONE();
		}
		if(($i === 0 || $i === 1) && $this->mode === "powered"){
			return VanillaBlocks::POWERED_RAIL()->setShape($this->shape)->setPowered(true);
		}
		$flat = $this->dx === 0 ? BlockLegacyMetadata::RAIL_STRAIGHT_NORTH_SOUTH : BlockLegacyMetadata::RAIL_STRAIGHT_EAST_WEST;
		return VanillaBlocks::RAIL()->setShape($i === 0 || $i === 1 ? $this->shape : $flat);
	}

	public function getBlockCollisionBoxes(AxisAlignedBB $bb) : array{
		$boxes = [];
		if($this->mode === "wall"){
			$boxes[] = AxisAlignedBB::one()->offset($this->dx, 1, $this->dz);
		}
		for($i = -2; $i <= 4; ++$i){
			$box = AxisAlignedBB::one()->offset($i * $this->dx, max(0, min(2, $i)) - 1, $i * $this->dz);
			if($bb->intersectsWith($box)){
				$boxes[] = $box;
			}
		}
		return $boxes;
	}
};
$locationProp = $entityRef->getProperty("location");
$cartRef = new ReflectionClass(Minecart::class);
$changeMovement = $cartRef->getMethod("tryChangeMovement");
$moveCart = $cartRef->getMethod("move");
(new ReflectionProperty(Player::class, "gamemode"))->setValue($playerMock, GameMode::SURVIVAL);
foreach([
	BlockLegacyMetadata::RAIL_ASCENDING_EAST => [1, 0, 270],
	BlockLegacyMetadata::RAIL_ASCENDING_WEST => [-1, 0, 90],
	BlockLegacyMetadata::RAIL_ASCENDING_NORTH => [0, -1, 180],
	BlockLegacyMetadata::RAIL_ASCENDING_SOUTH => [0, 1, 0],
] as $shape => [$dx, $dz, $yaw]){
	$track->shape = $shape;
	$track->dx = $dx;
	$track->dz = $dz;
	foreach(["rider", "push", "downhill", "powered", "wall"] as $mode){
		$track->mode = $mode;
		$down = $mode === "downhill";
		[$cart] = $makeCartForReload(Minecart::class, (new Vector3($dx, 0, $dz))->multiply($down ? -0.2 : ($mode === "powered" ? 0.15 : 0.0)));
		$start = $down ? 2 : -1;
		$locationProp->setValue($cart, new Location(0.5 + $dx * $start, $down ? 2.0625 : 0.0625, 0.5 + $dz * $start, $track, $yaw, 0));
		$entityRef->getMethod("recalculateBoundingBox")->invoke($cart);
		$entityRef->getProperty("id")->setValue($cart, 1);
		$track->pusher = $mode === "push" ? $playerMock : null;
		$closedProp->setValue($cart, false);
		if($mode === "rider" || $mode === "wall"){
			(new ReflectionProperty(Minecart::class, "rider"))->setValue($cart, $playerMock);
			$cart->setRiderForwardInput(1.0);
		}
		try{
			for($tick = 0; $tick < 50; ++$tick){
				$pos = $cart->getLocation();
				$locationProp->setValue($playerMock, new Location($pos->x - 0.7 * $dx, $pos->y, $pos->z - 0.7 * $dz, $track, $yaw, 0));
				$changeMovement->invoke($cart);
				$v = $cart->getMotion();
				$moveCart->invoke($cart, $v->x, $v->y, $v->z);
				$pos = $cart->getLocation();
				$distance = ($pos->x - 0.5) * $dx + ($pos->z - 0.5) * $dz;
				if($down ? $distance < -0.6 : $distance > 1.6){
					break;
				}
			}
			if($mode === "wall"){
				check($distance >= 0.0 && $distance <= 0.011, "slope $shape stops before a blocked exit");
			}else{
				check($tick < 50 && abs($pos->y - ($down ? 0.0625 : 2.0625)) < 0.001, "slope $shape with $mode reaches level rail");
			}
		}finally{
			$closedProp->setValue($cart, true);
		}
	}
}

echo "-- Minecart turns\n";
$bend = new class extends World{
	/** @var array<int, array<int, int>> */
	public array $rails = [];

	public function __construct(){}
	public function isLoaded() : bool{ return true; }
	public function onEntityMoved(Entity $entity) : void{}
	public function getNearbyEntities(AxisAlignedBB $bb, ?Entity $entity = null) : array{ return []; }
	public function getBlockCollisionBoxes(AxisAlignedBB $bb) : array{ return []; }

	public function getBlockAt(int $x, int $y, int $z, bool $cached = true, bool $addToCache = true) : Block{
		return $y === 0 && isset($this->rails[$x][$z])
			? VanillaBlocks::RAIL()->setShape($this->rails[$x][$z])
			: VanillaBlocks::AIR();
	}
};

$ns = BlockLegacyMetadata::RAIL_STRAIGHT_NORTH_SOUTH;
$ew = BlockLegacyMetadata::RAIL_STRAIGHT_EAST_WEST;
$se = BlockLegacyMetadata::RAIL_CURVE_SOUTHEAST;
$sw = BlockLegacyMetadata::RAIL_CURVE_SOUTHWEST;
$nw = BlockLegacyMetadata::RAIL_CURVE_NORTHWEST;
$ne = BlockLegacyMetadata::RAIL_CURVE_NORTHEAST;
foreach([
	"SE" => [[0, 1, $ns], [0, 0, $se], [1, 0, $ew]],
	"SW" => [[0, 1, $ns], [0, 0, $sw], [-1, 0, $ew]],
	"NW" => [[0, -1, $ns], [0, 0, $nw], [-1, 0, $ew]],
	"NE" => [[0, -1, $ns], [0, 0, $ne], [1, 0, $ew]],
	"U-turn north" => [[0, -1, $ns], [0, 0, $ne], [1, 0, $nw], [1, -1, $ns]],
	"U-turn east" => [[1, 0, $ew], [0, 0, $se], [0, 1, $ne], [1, 1, $ew]],
	"U-turn west" => [[-1, 0, $ew], [0, 0, $sw], [0, 1, $nw], [-1, 1, $ew]],
	"U-turn south" => [[0, 1, $ns], [0, 0, $se], [1, 0, $sw], [1, 1, $ns]],
	"S-turn" => [[0, 1, $ns], [0, 0, $se], [1, 0, $nw], [1, -1, $ns]],
] as $label => $route){
	$bend->rails = [];
	foreach($route as [$x, $z, $shape]){
		$bend->rails[$x][$z] = $shape;
	}
	foreach([$route, array_reverse($route)] as $reverse => $path){
		[$x, $z] = $path[0];
		[$endX, $endZ] = $path[count($path) - 1];
		$dir = new Vector3($path[1][0] - $x, 0, $path[1][1] - $z);
		foreach([[0.15, true], [0.4, true], [0.15, false], [0.4, false]] as [$speed, $riding]){
			$failures = 0;
			foreach([0.0, 0.1, 0.2, 0.3, 0.4] as $offset){
				[$cart] = $makeCartForReload(Minecart::class, $dir->multiply($speed));
				$locationProp->setValue($cart, new Location($x + 0.5 + $dir->x * $offset, 0.0625, $z + 0.5 + $dir->z * $offset, $bend, 0, 0));
				$entityRef->getMethod("recalculateBoundingBox")->invoke($cart);
				$entityRef->getProperty("id")->setValue($cart, 1);
				$closedProp->setValue($cart, false);
				if($riding){
					$yaw = rad2deg(atan2(-$dir->x, $dir->z));
					$locationProp->setValue($playerMock, new Location(0, 0, 0, $bend, $yaw, 0));
					$cartRef->getProperty("rider")->setValue($cart, $playerMock);
					$cart->setRiderForwardInput(1.0);
				}
				try{
					for($tick = 0; $tick < 35; ++$tick){
						$changeMovement->invoke($cart);
						$v = $cart->getMotion();
						$moveCart->invoke($cart, $v->x, $v->y, $v->z);
						$pos = $cart->getLocation()->floor();
						if($pos->x == $endX && $pos->z == $endZ){
							continue 2;
						}
						if(!isset($bend->rails[(int) $pos->x][(int) $pos->z])){
							break;
						}
					}
					++$failures;
				}finally{
					$closedProp->setValue($cart, true);
				}
			}
			$mode = $riding ? "ridden" : "empty";
			check($failures === 0, "$label direction $reverse $mode at $speed blocks/tick ($failures missed exits)");
		}
	}
}

echo "\n" . ($failed === 0 ? "ALL $passed TESTS PASSED\n" : "$failed FAILURE(S) out of " . ($passed + $failed) . "\n");
exit($failed === 0 ? 0 : 1);
