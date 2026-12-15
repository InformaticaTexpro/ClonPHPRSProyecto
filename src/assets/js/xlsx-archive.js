'use strict';

(() => {
  // Empaqueta OpenXML en un ZIP sin compresión, como Control de Clientes.
  function xlsxArchive(files) {
    const encoder = new TextEncoder();
    const crcTable = Array.from({length:256},(_,value) => {
      for (let bit=0;bit<8;bit++) value = (value >>> 1) ^ (value & 1 ? 0xedb88320 : 0);
      return value >>> 0;
    });
    const entries = [], directory = [];
    let offset = 0, directorySize = 0;
    for (const [path,content] of Object.entries(files)) {
      const name = encoder.encode(path), data = encoder.encode(content);
      let crc = 0xffffffff;
      for (const byte of data) crc = crcTable[(crc ^ byte) & 255] ^ (crc >>> 8);
      crc ^= 0xffffffff;

      const local = new DataView(new ArrayBuffer(30 + name.length));
      local.setUint32(0,0x04034b50,true);
      local.setUint16(4,20,true);
      local.setUint16(12,33,true);
      local.setUint32(14,crc,true);
      local.setUint32(18,data.length,true);
      local.setUint32(22,data.length,true);
      local.setUint16(26,name.length,true);
      new Uint8Array(local.buffer,30).set(name);

      const central = new DataView(new ArrayBuffer(46 + name.length));
      central.setUint32(0,0x02014b50,true);
      central.setUint16(4,20,true);
      central.setUint16(6,20,true);
      central.setUint16(14,33,true);
      central.setUint32(16,crc,true);
      central.setUint32(20,data.length,true);
      central.setUint32(24,data.length,true);
      central.setUint16(28,name.length,true);
      central.setUint32(42,offset,true);
      new Uint8Array(central.buffer,46).set(name);

      entries.push(local.buffer,data);
      directory.push(central.buffer);
      offset += local.byteLength + data.length;
      directorySize += central.byteLength;
    }
    const end = new DataView(new ArrayBuffer(22));
    end.setUint32(0,0x06054b50,true);
    end.setUint16(8,directory.length,true);
    end.setUint16(10,directory.length,true);
    end.setUint32(12,directorySize,true);
    end.setUint32(16,offset,true);
    return new Blob([...entries,...directory,end.buffer],{type:'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'});
  }

  window.TexproXlsx = { archive: xlsxArchive };
})();
