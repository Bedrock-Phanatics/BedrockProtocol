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
use pmmp\encoding\LE;
use pmmp\encoding\VarInt;
use pocketmine\network\mcpe\protocol\types\inventory\stackrequest\ItemStackRequest;
use pocketmine\network\mcpe\protocol\types\ResourcePackClientResponseStatus;
use function hex2bin;
use function str_repeat;
use function substr;

/**
 * Malformed input must only ever surface as PacketDecodeException, since that is all a server catches.
 */
final class DecodeErrorsTest extends TestCase{

	private static function decode(Packet $packet, string $bytes) : void{
		$packet->decode(new ByteBufferReader($bytes));
	}

	public function testUnknownInputFlagIsMalformed() : void{
		$out = new ByteBufferWriter();
		VarInt::writeUnsignedInt($out, ProtocolInfo::PLAYER_AUTH_INPUT_PACKET);
		for($i = 0; $i < 8; ++$i){
			LE::writeFloat($out, 0.0);
		}
		VarInt::writeUnsignedInt($out, 1);
		VarInt::writeSignedInt($out, 1000);

		$this->expectException(PacketDecodeException::class);
		self::decode(new PlayerAuthInputPacket(), $out->getData());
	}

	public function testTruncatedNbtIsMalformed() : void{
		$bytes = hex2bin("7c" . "00" . "0a00");
		self::assertNotFalse($bytes);

		$this->expectException(PacketDecodeException::class);
		self::decode(new LevelEventGenericPacket(), $bytes);
	}

	public function testOutOfRangeBookPageIsMalformed() : void{
		foreach([-1, 50] as $page){
			$packet = new BookEditPacket();
			$packet->inventorySlot = 0;
			$packet->type = BookEditPacket::TYPE_DELETE_PAGE;
			$packet->pageNumber = 0;
			$out = new ByteBufferWriter();
			$packet->encode($out);
			$bytes = $out->getData();
			//the page number is the trailing varint of a delete page edit
			$out = new ByteBufferWriter();
			VarInt::writeSignedInt($out, $page);
			$bytes = substr($bytes, 0, -1) . $out->getData();
			try{
				self::decode(new BookEditPacket(), $bytes);
				self::fail("Page $page accepted");
			}catch(PacketDecodeException $e){
				self::assertStringContainsString("out of range", $e->getMessage());
			}
		}
	}

	public function testTooManyPackIdsAreMalformed() : void{
		$out = new ByteBufferWriter();
		ResourcePackClientResponsePacket::create(ResourcePackClientResponseStatus::SEND_PACKS, [])->encode($out);
		$bytes = substr($out->getData(), 0, -1);
		$out = new ByteBufferWriter();
		VarInt::writeUnsignedInt($out, ListSizeLimits::RESOURCE_PACK_CLIENT_RESPONSE_PACK_IDS + 1);

		$this->expectException(PacketDecodeException::class);
		self::decode(new ResourcePackClientResponsePacket(), $bytes . $out->getData());
	}

	public function testOverlongFilterStringIsMalformed() : void{
		$request = new ItemStackRequest(1, [], [str_repeat("\u{1f600}", 1000)], 0);
		$out = new ByteBufferWriter();
		$request->write($out);
		self::assertSame([str_repeat("\u{1f600}", 1000)], ItemStackRequest::read(new ByteBufferReader($out->getData()))->getFilterStrings());

		$request = new ItemStackRequest(1, [], [str_repeat("a", 1001)], 0);
		$out = new ByteBufferWriter();
		$request->write($out);
		$this->expectException(PacketDecodeException::class);
		ItemStackRequest::read(new ByteBufferReader($out->getData()));
	}

	public function testUnknownTextTypeIsMalformed() : void{
		$bytes = hex2bin("09" . "00" . "00" . "0e" . "00" . "00" . "00");
		self::assertNotFalse($bytes);

		$this->expectException(PacketDecodeException::class);
		self::decode(new TextPacket(), $bytes);
	}
}
