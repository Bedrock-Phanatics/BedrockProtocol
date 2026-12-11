<?php

/*
 * This file is part of BedrockProtocol.
 * Copyright (C) 2014-2022 PocketMine Team <https://github.com/pmmp/BedrockProtocol>
 *
 * BedrockProtocol is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

declare(strict_types=1);

namespace pocketmine\network\mcpe\protocol;

use PHPUnit\Framework\TestCase;
use pmmp\encoding\ByteBufferReader;
use pmmp\encoding\ByteBufferWriter;
use pocketmine\network\mcpe\protocol\types\camera\CameraAimAssistTargetMode;
use pocketmine\network\mcpe\protocol\types\camera\CameraPresetAimAssist;
use pocketmine\network\mcpe\protocol\types\chat\SignedChat;
use pocketmine\network\mcpe\protocol\types\CompressionAlgorithm;
use pocketmine\network\mcpe\protocol\types\EducationSettingsExternalLinkSettings;
use pocketmine\network\mcpe\protocol\types\Experiments;
use pocketmine\network\mcpe\protocol\types\inventory\ItemStack;
use pocketmine\network\mcpe\protocol\types\inventory\ItemStackWrapper;
use pocketmine\network\mcpe\protocol\types\resourcepacks\EditorPackType;
use pocketmine\network\mcpe\protocol\types\SCTPRecoveryProfile;
use function array_fill;
use function str_repeat;
use function substr_replace;

class WireLayoutTest extends TestCase{

	public function testCameraPresetAimAssistTargetModeIsInt32() : void{
		$bytes = "\x00\x01\x01\x00\x00\x00\x00\x00";
		$in = new ByteBufferReader($bytes);
		$aimAssist = CameraPresetAimAssist::read($in);
		self::assertSame(0, $in->getUnreadLength());
		self::assertSame(CameraAimAssistTargetMode::DISTANCE, $aimAssist->getTargetMode());

		$out = new ByteBufferWriter();
		$aimAssist->write($out);
		self::assertSame($bytes, $out->getData());
	}

	public function testExternalLinkSettingsKeepFieldOrder() : void{
		$bytes = "\x03url\x04name";
		$settings = EducationSettingsExternalLinkSettings::read(new ByteBufferReader($bytes));
		self::assertSame("url", $settings->getUrl());
		self::assertSame("name", $settings->getDisplayName());

		$out = new ByteBufferWriter();
		$settings->write($out);
		self::assertSame($bytes, $out->getData());
	}

	public function testNetworkSettingsEndsWithRecoveryProfile() : void{
		$packet = NetworkSettingsPacket::create(1, CompressionAlgorithm::ZLIB, false, 0, 0.0, SCTPRecoveryProfile::BALANCED);
		$out = new ByteBufferWriter();
		$packet->encode($out);
		self::assertSame("\x8f\x01\x01\x00\x00\x00\x00\x00\x00\x00\x00\x00\x02", $out->getData());

		$in = new ByteBufferReader($out->getData());
		$decoded = new NetworkSettingsPacket();
		$decoded->decode($in);
		self::assertSame(SCTPRecoveryProfile::BALANCED, $decoded->getRecoveryProfile());
		self::assertSame(0, $in->getUnreadLength());
	}

	public function testNetworkSettingsUsesUint16NoCompressionValue() : void{
		$packet = NetworkSettingsPacket::create(0, CompressionAlgorithm::NONE, false, 0, 0.0, SCTPRecoveryProfile::CONSERVATIVE);
		$out = new ByteBufferWriter();
		$packet->encode($out);
		self::assertSame("\x8f\x01\x00\x00\xff\xff\x00\x00\x00\x00\x00\x00\x00", $out->getData());
		self::assertSame(0xff, CompressionAlgorithm::NONE->value);

		$decoded = new NetworkSettingsPacket();
		$decoded->decode(new ByteBufferReader($out->getData()));
		self::assertSame(CompressionAlgorithm::NONE, $decoded->getCompressionAlgorithm());
	}

	public function testResourcePackStackRejectsUnknownEditorPackFlags() : void{
		$flags = EditorPackType::CORE | EditorPackType::ANNOTATION;
		$packet = ResourcePackStackPacket::create([], false, ProtocolInfo::MINECRAFT_VERSION_NETWORK, new Experiments([], false), $flags);
		$out = new ByteBufferWriter();
		$packet->encode($out);

		$decoded = new ResourcePackStackPacket();
		$decoded->decode(new ByteBufferReader($out->getData()));
		self::assertSame($flags, $decoded->editorPackTypes);

		$this->expectException(PacketDecodeException::class);
		$decoded->decode(new ByteBufferReader(substr_replace($out->getData(), "\x04", -1)));
	}

	public function testVirtualContainerOpenEnforcesSlotAndTitleBounds() : void{
		$title = str_repeat("\u{00e9}", 128);
		$slot = ItemStackWrapper::legacy(ItemStack::null());
		$slots = array_fill(0, ListSizeLimits::VIRTUAL_CONTAINER_OPEN_SLOTS, $slot);
		$packet = VirtualContainerOpenPacket::create(5, 1, $title, $slots);
		$out = new ByteBufferWriter();
		$packet->encode($out);

		$decoded = new VirtualContainerOpenPacket();
		$decoded->decode(new ByteBufferReader($out->getData()));
		self::assertSame(1, $decoded->getSessionId());
		self::assertSame($title, $decoded->getTitle());
		self::assertCount(ListSizeLimits::VIRTUAL_CONTAINER_OPEN_SLOTS, $decoded->getSlots());

		foreach([
			VirtualContainerOpenPacket::create(5, 0, $title, $slots),
			VirtualContainerOpenPacket::create(5, 1, $title . "a", $slots),
			VirtualContainerOpenPacket::create(5, 1, $title, []),
			VirtualContainerOpenPacket::create(5, 1, $title, [...$slots, $slot]),
		] as $invalid){
			try{
				$invalid->encode(new ByteBufferWriter());
				self::fail("Invalid virtual container was encoded");
			}catch(\InvalidArgumentException $e){
				self::assertStringStartsWith("Virtual container", $e->getMessage());
			}
		}
	}

	public function testSignedChatAuthorLimitCountsBytes() : void{
		$author = str_repeat("\u{00e9}", 96);
		$signed = new SignedChat("", "", "", "message", "", $author, "");
		$out = new ByteBufferWriter();
		$signed->write($out);
		self::assertSame($author, SignedChat::read(new ByteBufferReader($out->getData()))->getAuthorName());

		$this->expectException(\InvalidArgumentException::class);
		(new SignedChat("", "", "", "message", "", $author . "a", ""))->write(new ByteBufferWriter());
	}

	public function testTranslatedTextQueuePrecedesChatIds() : void{
		$bytes = "\x09\x01\x02\x02\x03key\x01\x03arg\x01\x01x\x01p\x01\x01f";
		$in = new ByteBufferReader($bytes);
		$packet = new TextPacket();
		$packet->decode($in);
		self::assertSame(["arg"], $packet->parameters);
		self::assertTrue($packet->queue);
		self::assertSame("x", $packet->xboxUserId);
		self::assertSame("p", $packet->platformChatId);
		self::assertSame("f", $packet->filteredMessage);
		self::assertSame(0, $in->getUnreadLength());

		$out = new ByteBufferWriter();
		$packet->encode($out);
		self::assertSame($bytes, $out->getData());
	}
}
