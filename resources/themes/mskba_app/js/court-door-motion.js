// In hinge coordinates the free edge is +X. Closing moves toward swingSign * Z.
export function doorStep(d,x,z,radius){
    const sign=d.swingSign??d.sign,clearance=radius+d.thickness/2+.12;
    const tip=d.width+radius+.14;
    if(z*sign<=-radius-d.thickness/2+.01)return null;
    if(x<tip-.06&&z*sign>0)return {x:tip,z:sign*Math.max(clearance,Math.abs(z))};
    return {x:tip,z:-sign*clearance};
}
export function pushDistance(d,point,dir){
    if(!d.target||!d.open||d.absent||Math.abs(dir.z)<.1)return Infinity;
    const distance=-point.z/dir.z,x=point.x+dir.x*distance;
    return distance>0&&distance<=1.22&&x>=0&&x<=d.width?distance:Infinity;
}
export function closeByPush(d,strength){
    d.pendingSwing=null;d.target=false;d.handleTime=1;
    d.closeSpeed=.65+2.65*strength;
}